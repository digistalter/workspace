<?php

declare(strict_types=1);

namespace App\Calendar;

use App\Entity\Event;
use App\Entity\EventAttendee;
use App\Entity\Member;
use App\Entity\WorkspaceSettings;
use App\Entity\Workplace;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Baut die Kalenderdaten für eine Person: eigene Einträge, die der anderen (gefiltert) und gemeinsame Termine.
 * Gefiltert wird hier auf dem Server: private Einträge und Personen ohne „Einzelheiten zeigen“ liefern nur „Belegt“.
 */
final class CalendarView
{
    /** @var array<int, list<array{email: string, name: string, status: string}>> */
    private array $guestsOf = [];

    public function __construct(private readonly EntityManagerInterface $em, private readonly \App\Contacts\ContactService $contacts, private readonly TaskView $tasks, private readonly PresenceHistory $history, private readonly Blocks $blocks) {}

    public function state(): string
    {
        return $this->em->find(WorkspaceSettings::class, 1)?->getHolidayState() ?? '';
    }

    /** @return array<string, mixed> */
    public function build(Member $me, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $members = $this->em->getRepository(Member::class)->findBy([], ['id' => 'ASC']);
        $events = $this->em->createQuery(
            'SELECT e, o FROM '.Event::class.' e JOIN e.owner o WHERE (e.recurrence = \'\' AND e.startsAt < :to AND e.endsAt >= :from) OR (e.recurrence <> \'\' AND e.startsAt < :to)'
        )->setParameters(['from' => $from, 'to' => $to])->getResult();
        /** @var list<Event> $events */
        $attendees = [];
        if ($events) {
            foreach ($this->em->getRepository(EventAttendee::class)->findBy(['event' => $events]) as $a) {
                $attendees[$a->getEvent()->getId()][] = $a;
            }
        }
        $this->guestsOf = [];
        if ($events) {
            foreach ($this->em->getRepository(\App\Entity\EventGuest::class)->findBy(['event' => $events], ['id' => 'ASC']) as $g) {
                $this->guestsOf[$g->getEvent()->getId()][] = ['email' => $g->getEmail(), 'name' => $g->getName(), 'status' => $g->getStatus()];
            }
        }
        $this->blocks->preload($events);
        $out = [];
        foreach ($events as $e) {
            $att = $attendees[$e->getId()] ?? [];
            $mineAtt = null;
            foreach ($att as $a) {
                if ($a->getMember() === $me) {
                    $mineAtt = $a;
                }
            }
            $isOwner = $e->getOwner() === $me;
            // Ganz abgesagt: nur für Eingeladene sichtbar, bis zum Tag danach oder bis sie es wegräumen
            if (null !== $e->getCancelledAt() && (null === $mineAtt || $mineAtt->isDismissed() || $e->getEndsAt() < new \DateTimeImmutable('today'))) {
                continue;
            }
            foreach (Recurrence::occurrences($e, $from, $to) as [$s, $end]) {
                $out[] = $this->json($e, $me, $isOwner, $mineAtt, $att, $s, $end);
            }
        }

        // Abonnierte Kalender (nur die eigenen Abos)
        $subs = $this->em->createQuery('SELECT e, s FROM '.\App\Entity\SubscriptionEvent::class.' e JOIN e.subscription s WHERE s.member = :me AND e.startsAt < :to AND e.endsAt >= :from')
            ->setParameters(['me' => $me, 'from' => $from, 'to' => $to])->getResult();
        foreach ($subs as $se) {
            /** @var \App\Entity\SubscriptionEvent $se */
            $fmt = 'Y-m-d\TH:i';
            $out[] = ['id' => (int) $se->getId(), 'occ' => $se->getStartsAt()->format('Y-m-d'), 'owner' => $me->getId(), 'start' => $se->getStartsAt()->format($fmt), 'end' => $se->getEndsAt()->format($fmt),
                'allDay' => $se->isAllDay(), 'mine' => true, 'host' => false, 'busy' => false, 'repeat' => false, 'kind' => 'sub', 'title' => $se->getTitle(), 'location' => $se->getLocation(),
                'sub' => $se->getSubscription()->getId(), 'subName' => $se->getSubscription()->getName(), 'color' => $se->getSubscription()->getColor(), 'with' => [], 'guests' => []];
        }

        return [
            'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'),
            'members' => array_map(static fn (Member $m) => ['id' => $m->getId(), 'name' => $m->getName(), 'first' => $m->getFirstName(), 'color' => $m->getColor(), 'avatar' => $m->getAvatar(), 'details' => $m->isShowDetails(), 'workdays' => $m->getWorkdays()], $members),
            'events' => $out,
            'holidays' => $this->holidays($from, $to),
            'birthdays' => $this->contacts->birthdays($me, $from, $to),
            'presence' => $this->presence($me, $members, $from, $to),
            'todo' => $this->tasks->calendar($me, $from, $to),
            'vacation' => $this->vacationSummary($me),
            'subscriptions' => array_map(static fn (\App\Entity\Subscription $x) => ['id' => $x->getId(), 'name' => $x->getName(), 'color' => $x->getColor(), 'error' => $x->getError()], $this->em->getRepository(\App\Entity\Subscription::class)->findBy(['member' => $me], ['id' => 'ASC'])),
        ];
    }

    /**
     * @param list<EventAttendee> $att
     *
     * @return array<string, mixed>
     */
    private function json(Event $e, Member $me, bool $isOwner, ?EventAttendee $mine, array $att, \DateTimeImmutable $s, \DateTimeImmutable $end): array
    {
        $participant = $isOwner || null !== $mine;
        $details = $participant || 'vac' === $e->getKind() || ($e->getOwner()->isShowDetails() && !$e->isPrivate());
        $base = [
            'id' => $e->getId(), 'occ' => $s->format('Y-m-d'), 'owner' => $e->getOwner()->getId(),
            'start' => $s->format('Y-m-d\TH:i'), 'end' => $end->format('Y-m-d\TH:i'), 'allDay' => $e->isAllDay(),
            'mine' => $participant, 'host' => $isOwner, 'busy' => !$details, 'repeat' => '' !== $e->getRepeat(), 'free' => $e->isFree(),
        ];
        if (!$details) {
            // Frei und privat: nur ein blasser Rahmen, ohne Titel
            return $base + ['kind' => 'busy', 'title' => $e->isFree() ? '' : 'Belegt'];
        }
        $with = array_map(static fn (EventAttendee $a) => ['id' => $a->getMember()->getId(), 'status' => $a->getStatus()], $att);

        return $base + [
            'kind' => $e->getKind(), 'title' => 'vac' === $e->getKind() ? 'Urlaub' : $e->getTitle(),
            'location' => $e->getLocation(), 'note' => $participant || !$e->isPrivate() ? $e->getNote() : '',
            'private' => $e->isPrivate(), 'reminder' => $isOwner || $mine ? $e->getReminder() : null,
            'travel' => $e->getTravel(), 'buffer' => $e->getBuffer(),
            // Arbeitsblock: gewählte Aufgaben; ältere Blöcke ohne Aufgabe behalten ihre eigene Liste
            ...('task' === $e->getKind() ? $this->blockJson($e, $s->format('Y-m-d')) : ['tasks' => [], 'picks' => []]),
            'repeatRule' => $e->getRepeat(), 'repeatUntil' => $e->getRepeatUntil()?->format('Y-m-d'), 'with' => $with, 'myStatus' => $mine?->getStatus(),
            'unseen' => null !== $mine && !$mine->isSeen(), 'changeNote' => null !== $mine ? $e->getChangeNote() : null,
            'cancelled' => null !== $e->getCancelledAt(),
            'guests' => $participant ? ($this->guestsOf[$e->getId()] ?? []) : [], 'guestAccount' => $isOwner ? $e->getGuestAccount()?->getId() : null,
            'vacationDays' => $isOwner ? $e->getVacationDays() : null, 'halfStart' => $e->isHalfStart(), 'halfEnd' => $e->isHalfEnd(),
        ];
    }

    /** @return array{tasks: list<array<string, mixed>>, picks: list<array<string, mixed>>} */
    private function blockJson(Event $e, string $occ): array
    {
        $j = Blocks::json($this->blocks->forOcc($e, $occ));
        if (!$j['picks'] && $e->getTasks()) {
            return ['tasks' => $e->getTasksFor($occ), 'picks' => []];
        }

        return $j;
    }

    /** @return array<string, string> */
    private function holidays(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $out = [];
        for ($y = (int) $from->format('Y'); $y <= (int) $to->format('Y'); ++$y) {
            foreach (Holidays::forYear($y, $this->state()) as $d => $name) {
                if ($d >= $from->format('Y-m-d') && $d < $to->format('Y-m-d')) {
                    $out[$d] = $name;
                }
            }
        }

        return $out;
    }

    /**
     * Homeoffice-Leiste: je Tag die Personen im Homeoffice und, an Tagen an denen die meisten arbeiten, wer frei hat.
     * Festgeschriebene Tage (Vergangenheit) zeigen nur, was gespeichert ist; vor Beginn der Geschichte gibt es nichts.
     *
     * @param list<Member> $members
     *
     * @return array<string, array{people: list<array{id: int|null, state: string}>, canHome: bool}>
     */
    public function presence(Member $me, array $members, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $today = new \DateTimeImmutable('today');
        $ws = $this->em->find(WorkspaceSettings::class, 1);
        $fixed = $ws?->getPresenceFixed() ?? $today->modify('-1 day');
        $start = max($from, $ws?->getPresenceSince() ?? $today);
        $editFrom = $this->history->editableFrom();
        $places = [];
        foreach ($this->em->createQuery('SELECT w FROM '.Workplace::class.' w WHERE w.day >= :a AND w.day < :b')->setParameters(['a' => $start, 'b' => $to])->getResult() as $w) {
            /** @var Workplace $w */
            $places[$w->getMember()->getId().'|'.$w->getDay()->format('Y-m-d')] = $w->getPlace();
        }
        $vac = $start < $to ? $this->history->vacation($start, $to) : [];
        $state = $this->state();
        $out = [];
        for ($d = $start; $d < $to; $d = $d->modify('+1 day')) {
            $ymd = $d->format('Y-m-d');
            $wd = ((int) $d->format('N')) - 1;
            $hol = Holidays::isHoliday($d, $state);
            $working = \count(array_filter($members, static fn (Member $m) => \in_array($wd, $m->getWorkdays(), true)));
            $row = [];
            foreach ($members as $m) {
                $k = $m->getId().'|'.$ymd;
                if ($hol || isset($vac[$k])) {
                    continue;
                }
                if ($d <= $fixed) {
                    if ('home' === ($places[$k] ?? null)) {
                        $row[] = ['id' => $m->getId(), 'state' => 'home'];
                    }
                    continue;
                }
                if (!\in_array($wd, $m->getWorkdays(), true)) {
                    if ($d >= $today && $working > 0 && $working * 2 >= \count($members)) {
                        $row[] = ['id' => $m->getId(), 'state' => 'off'];
                    }
                    continue;
                }
                $place = $places[$k] ?? (\in_array($wd, $m->getHomeofficeDays(), true) ? 'home' : 'office');
                if ('home' === $place) {
                    $row[] = ['id' => $m->getId(), 'state' => 'home'];
                }
            }
            // Kann ich hier Homeoffice eintragen (auch nachträglich)?
            $mineFree = !$hol && !isset($vac[$me->getId().'|'.$ymd]) && \in_array($wd, $me->getWorkdays(), true) && $d >= $editFrom;
            $out[$ymd] = ['people' => $row, 'canHome' => $mineFree];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function vacationSummary(Member $me): array
    {
        $year = (int) date('Y');
        $used = 0.0;
        $next = null;
        foreach ($this->em->getRepository(Event::class)->findBy(['owner' => $me, 'kind' => 'vac']) as $e) {
            $used += (float) (($e->getVacationDays() ?? [])[$year] ?? 0);
            if ($e->getStartsAt() >= new \DateTimeImmutable('today') && (null === $next || $e->getStartsAt() < $next)) {
                $next = $e->getStartsAt();
            }
        }
        // Jedes Jahr beginnt mit den vollen Tagen, Resturlaub wird nicht übernommen
        return ['year' => $year, 'used' => $used, 'total' => $me->getVacationDays(), 'next' => $next?->format('Y-m-d')];
    }

    /** Eingetragene Urlaubstage in einem Jahr */
    public function vacationIn(Member $me, int $year): float
    {
        $used = 0.0;
        foreach ($this->em->getRepository(Event::class)->findBy(['owner' => $me, 'kind' => 'vac']) as $e) {
            $used += (float) (($e->getVacationDays() ?? [])[$year] ?? 0);
        }

        return $used;
    }
}
