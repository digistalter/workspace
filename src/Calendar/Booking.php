<?php

declare(strict_types=1);

namespace App\Calendar;

use App\Entity\BookingLink;
use App\Entity\Event;
use App\Entity\EventAttendee;
use App\Entity\EventGuest;
use App\Entity\Member;
use App\Entity\SubscriptionEvent;
use App\Entity\WorkspaceSettings;
use Doctrine\ORM\EntityManagerInterface;

/** Terminlinks: freie Zeiten berechnen und buchen */
final class Booking
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly GuestInvites $invites) {}

    public static function hm(int $m): string { return \sprintf('%02d:%02d', intdiv($m, 60), $m % 60); }

    public static function minutes(string $hm): int
    {
        return preg_match('/^(\d{1,2}):(\d{2})$/', trim($hm), $x) ? min(1440, (int) $x[1] * 60 + (int) $x[2]) : 0;
    }

    /** Abstand der angebotenen Zeiten: so lang wie der Termin, zwischen 15 und 60 Minuten */
    public static function step(int $duration): int
    {
        return max(15, min(60, $duration));
    }

    /**
     * Freie Zeiten je Tag (nur Tage mit mindestens einer Zeit).
     *
     * @return array<string, list<string>> 'Y-m-d' => ['09:00', …]
     */
    public function slots(BookingLink $l, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $m = $l->getOwner();
        $earliest = $now->modify('+'.$l->getLead().' minutes');
        $from = $now->setTime(0, 0);
        $to = $l->until($now);
        $busy = $this->busy($m, $from, $to);
        $booked = $l->getMaxPerDay() > 0 ? $this->bookedPerDay($l, $from, $to) : [];
        $state = $this->em->find(WorkspaceSettings::class, 1)?->getHolidayState() ?? '';
        $step = self::step($l->getDuration());
        $out = [];
        for ($d = $from; $d < $to; $d = $d->modify('+1 day')) {
            if (!\in_array((int) $d->format('N') - 1, $m->getWorkdays(), true) || Holidays::isHoliday($d, $state)) {
                continue;
            }
            if ($l->getMaxPerDay() > 0 && ($booked[$d->format('Y-m-d')] ?? 0) >= $l->getMaxPerDay()) {
                continue;
            }
            $day = [];
            for ($t = $m->getWorkStart(); $t + $l->getDuration() <= $m->getWorkEnd(); $t += $step) {
                $s = $d->modify('+'.$t.' minutes');
                $e = $s->modify('+'.$l->getDuration().' minutes');
                if ($s < $earliest) {
                    continue;
                }
                $bs = $s->modify('-'.$l->getBufferBefore().' minutes');
                $be = $e->modify('+'.$l->getBufferAfter().' minutes');
                $free = true;
                foreach ($busy as [$x, $y]) {
                    if ($x < $be && $y > $bs) {
                        $free = false;
                        break;
                    }
                }
                if ($free) {
                    $day[] = self::hm($t);
                }
            }
            if ($day) {
                $out[$d->format('Y-m-d')] = $day;
            }
        }

        return $out;
    }

    /**
     * Buchungen über diesen Link je Tag (abgesagte zählen nicht).
     *
     * @return array<string, int>
     */
    public function bookedPerDay(BookingLink $l, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $out = [];
        foreach ($this->bookings($l, $from, $to) as $e) {
            $k = $e->getStartsAt()->format('Y-m-d');
            $out[$k] = ($out[$k] ?? 0) + 1;
        }

        return $out;
    }

    /** @return list<Event> Buchungen über diesen Link im Zeitraum, ohne abgesagte */
    public function bookings(BookingLink $l, \DateTimeImmutable $from, ?\DateTimeImmutable $to = null): array
    {
        $q = $this->em->createQueryBuilder()->select('e')->from(Event::class, 'e')
            ->where('e.bookingLink = :l AND e.cancelledAt IS NULL AND e.endsAt >= :from')->setParameter('l', $l)->setParameter('from', $from)
            ->orderBy('e.startsAt', 'ASC');
        if (null !== $to) {
            $q->andWhere('e.startsAt < :to')->setParameter('to', $to);
        }

        return $q->getQuery()->getResult();
    }

    /**
     * Belegte Zeiten einer Person: eigene Termine, Arbeitsblöcke und Urlaub, Einladungen (außer abgesagte), abonnierte Kalender.
     * Als frei angezeigte Einträge und ganztägige Termine (außer Urlaub) blockieren nicht.
     *
     * @return list<array{\DateTimeImmutable, \DateTimeImmutable}>
     */
    public function busy(Member $m, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $events = $this->em->createQuery(
            'SELECT e FROM '.Event::class.' e WHERE e.cancelledAt IS NULL AND ((e.recurrence = \'\' AND e.startsAt < :to AND e.endsAt >= :from) OR (e.recurrence <> \'\' AND e.startsAt < :to))'
        )->setParameters(['from' => $from, 'to' => $to])->getResult();
        /** @var list<Event> $events */
        $mine = [];
        foreach ($this->em->getRepository(EventAttendee::class)->findBy(['member' => $m]) as $a) {
            if ('no' !== $a->getStatus()) {
                $mine[$a->getEvent()->getId()] = true;
            }
        }
        $out = [];
        foreach ($events as $e) {
            if (($e->getOwner() !== $m && !isset($mine[$e->getId()])) || $e->isFree() || ($e->isAllDay() && 'vac' !== $e->getKind())) {
                continue;
            }
            foreach (Recurrence::occurrences($e, $from, $to) as [$s, $end]) {
                $out[] = $e->isAllDay() ? [$s->setTime(0, 0), $end->setTime(0, 0)->modify('+1 day')] : [$s->modify('-'.$e->getTravel().' minutes'), $end->modify('+'.$e->getBuffer().' minutes')];
            }
        }
        $subs = $this->em->createQuery('SELECT e FROM '.SubscriptionEvent::class.' e JOIN e.subscription s WHERE s.member = :m AND e.allDay = false AND e.startsAt < :to AND e.endsAt >= :from')
            ->setParameters(['m' => $m, 'from' => $from, 'to' => $to])->getResult();
        foreach ($subs as $se) {
            /** @var SubscriptionEvent $se */
            $out[] = [$se->getStartsAt(), $se->getEndsAt()];
        }

        return $out;
    }

    /**
     * Buchen. Liefert eine Fehlermeldung oder den Termin und ob die Bestätigung verschickt wurde.
     *
     * @param array{first: string, last: string, email: string, phone: string, message: string, kind: string} $who
     *
     * @return string|array{Event, bool}
     */
    public function book(BookingLink $l, string $day, string $time, array $who, string $baseUrl): string|array
    {
        if (!$l->offers($who['kind'])) {
            return 'Bitte wähle, wie der Termin stattfinden soll.';
        }
        if (!\in_array($time, $this->slots($l)[$day] ?? [], true)) {
            return 'Diese Zeit ist inzwischen vergeben. Bitte wähle eine andere.';
        }
        $start = new \DateTimeImmutable($day.' '.$time);
        $end = $start->modify('+'.$l->getDuration().' minutes');
        $m = $l->getOwner();
        $name = trim($who['first'].' '.$who['last']);
        $topic = '' !== $l->getTitle() ? $l->getTitle() : 'Termin';
        $phone = 'phone' === $who['kind'];
        $ev = new Event($m, 'event', mb_substr($topic.' mit '.$name, 0, 200), $start, $end, false);
        $ev->setLocation(match ($who['kind']) {
            'phone' => 'Rückruf: '.$who['phone'],
            'place' => $l->getAddress(),
            default => $l->getVideoUrl(),
        });
        $note = array_filter([
            $phone ? 'Rückruf unter '.$who['phone'] : ('' !== $who['phone'] ? 'Telefon: '.$who['phone'] : ''),
            'E-Mail: '.$who['email'],
            '' !== $who['message'] ? "Nachricht:\n".$who['message'] : '',
            'Gebucht über einen Terminlink.',
        ]);
        $ev->setNote(implode("\n\n", $note));
        $ev->setReminder(15);
        $ev->setBookingLink($l);
        $this->em->persist($ev);
        $guest = new EventGuest($ev, mb_strtolower(trim($who['email'])), $name, bin2hex(random_bytes(16)));
        $guest->respond('yes');
        $this->em->persist($guest);
        $this->em->flush();

        // Bestätigung an die Person, Hinweis an dich (Fehler beim Senden verhindern die Buchung nicht)
        $e = static fn (string $s) => htmlspecialchars($s, ENT_QUOTES);
        $intro = '<p>Hallo '.$e($name).',</p><p>dein Termin mit '.$e($m->getName()).' ist gebucht.</p>'
            .'<p><b>'.$e($topic).'</b><br>'.$e($this->invites->when($ev)).'</p>'
            .self::howHtml($l, $who['kind'], $who['phone']);
        $sent = $this->invites->confirmBooking($ev, $guest, $intro, $baseUrl);
        $this->invites->notifyOwner($ev, 'Neuer Termin', $name.' hat einen Termin gebucht.', $baseUrl);

        return [$ev, $sent];
    }

    /** Wie der Termin stattfindet, für Bestätigungsseite und -mail */
    public static function howHtml(BookingLink $l, string $kind, string $phone): string
    {
        $e = static fn (string $s) => htmlspecialchars($s, ENT_QUOTES);
        $first = $e($l->getOwner()->getFirstName());

        return match ($kind) {
            'phone' => '<p>'.$first.' ruft dich unter <b>'.$e($phone).'</b> an.</p>',
            'place' => '' !== $l->getAddress() ? '<p>Ort: <b>'.nl2br($e($l->getAddress())).'</b></p>' : '',
            default => '' !== $l->getVideoUrl() ? '<p>Videokonferenz: <a href="'.$e($l->getVideoUrl()).'">'.$e($l->getVideoUrl()).'</a></p>' : '<p>Den Link zur Videokonferenz bekommst du vor dem Termin.</p>',
        };
    }
}
