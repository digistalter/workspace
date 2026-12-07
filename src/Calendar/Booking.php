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
        $to = $l->getExpiresAt();
        if ($to <= $from) {
            return [];
        }
        $busy = $this->busy($m, $from, $to);
        $state = $this->em->find(WorkspaceSettings::class, 1)?->getHolidayState() ?? '';
        $step = self::step($l->getDuration());
        $out = [];
        for ($d = $from; $d < $to; $d = $d->modify('+1 day')) {
            if (!\in_array((int) $d->format('N') - 1, $m->getWorkdays(), true) || Holidays::isHoliday($d, $state)) {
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
     * Buchen. Liefert eine Fehlermeldung oder ob die Bestätigung verschickt wurde.
     *
     * @param array{name: string, email: string, phone: string, message: string} $who
     */
    public function book(BookingLink $l, string $day, string $time, array $who, string $baseUrl): string|bool
    {
        if (!$l->isOpen()) {
            return 'Dieser Link ist nicht mehr gültig.';
        }
        if (!\in_array($time, $this->slots($l)[$day] ?? [], true)) {
            return 'Diese Zeit ist inzwischen vergeben. Bitte wähle eine andere.';
        }
        $start = new \DateTimeImmutable($day.' '.$time);
        $end = $start->modify('+'.$l->getDuration().' minutes');
        $m = $l->getOwner();
        $title = ('' !== $l->getTitle() ? $l->getTitle() : 'Termin').' · '.$who['name'];
        $ev = new Event($m, 'event', $title, $start, $end, false);
        $ev->setLocation($l->isPhone() ? 'Rückruf: '.$who['phone'] : $l->getLocation());
        $note = array_filter([
            $l->isPhone() ? 'Rückruf unter '.$who['phone'] : ('' !== $who['phone'] ? 'Telefon: '.$who['phone'] : ''),
            'E-Mail: '.$who['email'],
            '' !== $who['message'] ? "Nachricht:\n".$who['message'] : '',
            'Gebucht über einen Terminlink.',
        ]);
        $ev->setNote(implode("\n\n", $note));
        $ev->setReminder(15);
        $this->em->persist($ev);
        $guest = new EventGuest($ev, mb_strtolower(trim($who['email'])), $who['name'], bin2hex(random_bytes(16)));
        $guest->respond('yes');
        $this->em->persist($guest);
        $l->book($ev, $who['name'], $who['email'], $who['phone'], $who['message']);
        $this->em->flush();

        // Bestätigung an die Person, Hinweis an dich (Fehler beim Senden verhindern die Buchung nicht)
        $e = static fn (string $s) => htmlspecialchars($s, ENT_QUOTES);
        $intro = '<p>Hallo '.$e($who['name']).',</p><p>dein Termin mit '.$e($m->getName()).' ist gebucht.</p>'
            .'<p><b>'.$e('' !== $l->getTitle() ? $l->getTitle() : 'Termin').'</b><br>'.$e($this->invites->when($ev)).'</p>'
            .self::howHtml($l, $who['phone']);
        $sent = $this->invites->confirmBooking($ev, $guest, $intro, $baseUrl);
        $this->invites->notifyOwner($ev, 'Neuer Termin', $who['name'].' hat einen Termin gebucht.', $baseUrl);

        return $sent;
    }

    /** Wie der Termin stattfindet, für Bestätigungsseite und -mail */
    public static function howHtml(BookingLink $l, string $phone): string
    {
        $e = static fn (string $s) => htmlspecialchars($s, ENT_QUOTES);
        $first = $e($l->getOwner()->getFirstName());

        return match ($l->getKind()) {
            'phone' => '<p>'.$first.' ruft dich unter <b>'.$e($phone).'</b> an.</p>',
            'place' => '' !== $l->getLocation() ? '<p>Ort: <b>'.nl2br($e($l->getLocation())).'</b></p>' : '',
            default => '' !== $l->getLocation() ? '<p>Videokonferenz: <a href="'.$e($l->getLocation()).'">'.$e($l->getLocation()).'</a></p>' : '<p>Den Link zur Videokonferenz bekommst du vor dem Termin.</p>',
        };
    }

    /** Abgelaufene und vergangene Links entfernen */
    public function cleanup(\DateTimeImmutable $now): int
    {
        $n = 0;
        foreach ($this->em->getRepository(BookingLink::class)->findAll() as $l) {
            $gone = null === $l->getBookedAt() ? $now >= $l->getExpiresAt() : (null === $l->getEvent() || $l->getEvent()->getEndsAt() < $now);
            if ($gone) {
                $this->em->remove($l);
                ++$n;
            }
        }
        $this->em->flush();

        return $n;
    }
}
