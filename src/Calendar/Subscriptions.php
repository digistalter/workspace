<?php

declare(strict_types=1);

namespace App\Calendar;

use App\Entity\Member;
use App\Entity\Subscription;
use App\Entity\SubscriptionEvent;
use Doctrine\ORM\EntityManagerInterface;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Abonnierte Kalender: iCalendar-Link abrufen (webcal, https, Dropbox, Nextcloud), Serien auflösen, zwischenspeichern.
 * Abgerufen wird auf dem Server, nie im Browser; interne Adressen sind gesperrt.
 */
final class Subscriptions
{
    public const MAX_BYTES = 5 * 1024 * 1024;
    public const MAX_EVENTS = 5000;
    public const REFRESH_MINUTES = 30;

    public function __construct(private readonly EntityManagerInterface $em, private readonly HttpClientInterface $http) {}

    /** webcal:// wird https://, Dropbox-Links werden zum direkten Download */
    public static function normalize(string $url): string
    {
        $url = trim($url);
        $url = (string) preg_replace('#^webcals?://#i', 'https://', $url);
        if (preg_match('#^https://(www\.)?dropbox\.com/#i', $url)) {
            $url = (string) preg_replace('/([?&])dl=0/', '$1dl=1', $url);
            if (!str_contains($url, 'dl=1')) {
                $url .= (str_contains($url, '?') ? '&' : '?').'dl=1';
            }
        }

        return $url;
    }

    /**
     * Abrufen und auflösen.
     *
     * @return array{name: string, events: list<array{title: string, location: string, start: \DateTimeImmutable, end: \DateTimeImmutable, allDay: bool}>, etag: string, notModified: bool}
     */
    public function fetch(string $url, string $etag = ''): array
    {
        $url = self::normalize($url);
        for ($hop = 0; $hop < 4; ++$hop) {
            $parts = parse_url($url);
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            $host = (string) ($parts['host'] ?? '');
            if (!\in_array($scheme, ['http', 'https'], true) || '' === $host) {
                throw new \RuntimeException('Bitte gib einen Link mit webcal://, https:// oder http:// ein.');
            }
            $ip = $this->publicIp($host);
            $res = $this->http->request('GET', $url, [
                'timeout' => 10, 'max_redirects' => 0, 'resolve' => [$host => $ip],
                'headers' => array_filter(['Accept' => 'text/calendar, */*', 'If-None-Match' => $etag ?: null]),
            ]);
            $code = $res->getStatusCode();
            if ($code >= 300 && $code < 400 && 304 !== $code) {
                $loc = $res->getHeaders(false)['location'][0] ?? '';
                $url = str_starts_with($loc, '/') ? $scheme.'://'.$host.$loc : $loc;
                continue;
            }
            if (304 === $code) {
                return ['name' => '', 'events' => [], 'etag' => $etag, 'notModified' => true];
            }
            if ($code >= 400) {
                throw new \RuntimeException('Der Kalender ist unter diesem Link nicht erreichbar.');
            }
            $body = '';
            foreach ($this->http->stream($res) as $chunk) {
                $body .= $chunk->getContent();
                if (\strlen($body) > self::MAX_BYTES) {
                    $res->cancel();
                    throw new \RuntimeException('Der Kalender ist größer als 5 MB.');
                }
            }

            return $this->parse($body) + ['etag' => (string) ($res->getHeaders(false)['etag'][0] ?? ''), 'notModified' => false];
        }
        throw new \RuntimeException('Zu viele Weiterleitungen.');
    }

    private function publicIp(string $host): string
    {
        try {
            return \App\Security\NetGuard::publicIp($host);
        } catch (\RuntimeException) {
            throw new \RuntimeException('Dieser Link zeigt auf eine interne Adresse oder einen unbekannten Server und lässt sich nicht abonnieren.');
        }
    }

    /**
     * iCalendar lesen und Serien für den Zeitraum ein Jahr zurück bis zwei Jahre voraus auflösen.
     *
     * @return array{name: string, events: list<array{title: string, location: string, start: \DateTimeImmutable, end: \DateTimeImmutable, allDay: bool}>}
     */
    public function parse(string $ics): array
    {
        try {
            $cal = Reader::read($ics, Reader::OPTION_FORGIVING);
        } catch (\Throwable) {
            throw new \RuntimeException('Unter diesem Link liegt kein Kalender im iCalendar-Format.');
        }
        if (!$cal instanceof VCalendar) {
            throw new \RuntimeException('Unter diesem Link liegt kein Kalender im iCalendar-Format.');
        }
        $name = trim((string) ($cal->{'X-WR-CALNAME'} ?? ''));
        $tz = new \DateTimeZone(date_default_timezone_get());
        try {
            $expanded = $cal->expand(new \DateTime('-1 year'), new \DateTime('+2 years'), $tz);
        } catch (\Throwable) {
            $expanded = $cal;
        }
        $out = [];
        foreach ($expanded->select('VEVENT') as $ev) {
            if (\count($out) >= self::MAX_EVENTS) {
                break;
            }
            if (!isset($ev->DTSTART)) {
                continue;
            }
            $allDay = !$ev->DTSTART->hasTime();
            $start = \DateTimeImmutable::createFromInterface($ev->DTSTART->getDateTime($tz))->setTimezone($tz);
            if (isset($ev->DTEND)) {
                $end = \DateTimeImmutable::createFromInterface($ev->DTEND->getDateTime($tz))->setTimezone($tz);
            } elseif (isset($ev->DURATION)) {
                $end = $start->add($ev->DURATION->getDateInterval());
            } else {
                $end = $allDay ? $start->modify('+1 day') : $start;
            }
            if ($allDay) {
                // iCalendar-Ende ist ausschließlich; im Workspace endet ein ganztägiger Eintrag am letzten Tag
                $start = $start->setTime(0, 0);
                $end = $end->setTime(0, 0)->modify('-1 day');
                if ($end < $start) {
                    $end = $start;
                }
            }
            $out[] = ['title' => trim((string) ($ev->SUMMARY ?? '')) ?: '(Ohne Titel)', 'location' => trim((string) ($ev->LOCATION ?? '')), 'start' => $start, 'end' => $end, 'allDay' => $allDay];
        }

        return ['name' => $name, 'events' => $out];
    }

    public function refresh(Subscription $s): void
    {
        try {
            $r = $this->fetch($s->getUrl(), $s->getEtag());
            if (!$r['notModified']) {
                $this->store($s, $r['events']);
            }
            $s->fetched($r['etag']);
        } catch (\Throwable $e) {
            $s->failed($e instanceof \RuntimeException ? $e->getMessage() : 'Der Kalender ließ sich nicht abrufen.');
        }
        $this->em->flush();
    }

    /** @param list<array{title: string, location: string, start: \DateTimeImmutable, end: \DateTimeImmutable, allDay: bool}> $events */
    public function store(Subscription $s, array $events): void
    {
        $this->em->createQuery('DELETE FROM '.SubscriptionEvent::class.' e WHERE e.subscription = :s')->setParameter('s', $s)->execute();
        foreach ($events as $e) {
            $this->em->persist(new SubscriptionEvent($s, $e['title'], $e['location'], $e['start'], $e['end'], $e['allDay']));
        }
        $this->em->flush();
    }

    /** Abos aktualisieren, die älter als 30 Minuten sind (beim Öffnen des Kalenders oder vom Cronjob) */
    public function refreshDue(?Member $m = null, int $max = 3): int
    {
        $qb = $this->em->createQueryBuilder()->select('s')->from(Subscription::class, 's')
            ->where('s.fetchedAt IS NULL OR s.fetchedAt < :due')->setParameter('due', new \DateTimeImmutable('-'.self::REFRESH_MINUTES.' minutes'))
            ->orderBy('s.fetchedAt', 'ASC')->setMaxResults($max);
        if (null !== $m) {
            $qb->andWhere('s.member = :m')->setParameter('m', $m);
        }
        $n = 0;
        foreach ($qb->getQuery()->getResult() as $s) {
            $this->refresh($s);
            ++$n;
        }

        return $n;
    }
}
