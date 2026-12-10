<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Calendar\CalendarView;
use App\Calendar\Holidays;
use App\Calendar\Recurrence;
use App\Calendar\VacationCounter;
use App\Entity\Event;
use App\Entity\EventAttendee;
use App\Entity\Member;
use App\Entity\Task;
use App\Entity\Workplace;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** Kalender: Einträge, gemeinsame Termine, Urlaub, Homeoffice, eigene Kalender-Einstellungen. */
#[Route('/api')]
final class CalendarController extends ApiBase
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly CalendarView $view, private readonly \App\Calendar\GuestInvites $invites, private readonly \App\Calendar\PresenceHistory $history) {}

    /** Suche nach Einträgen: eigene, eingeladene und die sichtbaren der anderen; nächstes Vorkommen zuerst */
    #[Route('/search/events', methods: ['GET'])]
    public function searchEvents(Request $r): JsonResponse
    {
        $q = mb_strtolower(trim((string) $r->query->get('q')));
        $me = $this->me();
        if (mb_strlen($q) < 2) {
            return new JsonResponse([]);
        }
        $attending = array_map(static fn (EventAttendee $x) => $x->getEvent()->getId(), $this->em->getRepository(EventAttendee::class)->findBy(['member' => $me]));
        $rows = $this->em->createQuery('SELECT e FROM '.Event::class.' e JOIN e.owner o WHERE e.cancelledAt IS NULL AND (LOWER(e.title) LIKE :q OR LOWER(e.location) LIKE :q)')
            ->setParameter('q', '%'.addcslashes($q, '%_').'%')->setMaxResults(200)->getResult();
        $today = new \DateTimeImmutable('today');
        $out = [];
        foreach ($rows as $e) {
            /** @var Event $e */
            $mine = $e->getOwner() === $me || \in_array($e->getId(), $attending, true);
            if ('vac' === $e->getKind() || (!$mine && ($e->isPrivate() || !$e->getOwner()->isShowDetails()))) {
                continue;
            }
            $occ = Recurrence::occurrences($e, $today, $today->modify('+1 year'))[0] ?? null;
            [$s, $end] = $occ ?? [$e->getStartsAt(), $e->getEndsAt()];
            $out[] = ['id' => $e->getId(), 'occ' => $s->format('Y-m-d'), 'title' => $e->getTitle(), 'location' => $e->getLocation(), 'kind' => $e->getKind(), 'owner' => $e->getOwner()->getId(),
                'start' => $s->format('Y-m-d\\TH:i'), 'allDay' => $e->isAllDay(), 'future' => null !== $occ || $end >= $today];
        }
        // Kommende zuerst (nächste oben), dann vergangene (jüngste oben)
        usort($out, static fn ($x, $y) => $x['future'] !== $y['future'] ? ($x['future'] ? -1 : 1) : ($x['future'] ? strcmp($x['start'], $y['start']) : strcmp($y['start'], $x['start'])));

        return new JsonResponse(\array_slice($out, 0, 5));
    }

    #[Route('/calendar', methods: ['GET'])]
    public function range(Request $r): JsonResponse
    {
        $from = $this->date((string) $r->query->get('from')) ?? new \DateTimeImmutable('monday this week');
        $to = $this->date((string) $r->query->get('to')) ?? $from->modify('+7 days');
        // Bis gut ein Jahr: die Tagesliste am Handy lädt beim Scrollen bis zu 392 Tage
        if ($to <= $from || $from->diff($to)->days > 400) {
            return $this->fail('Ungültiger Zeitraum.');
        }

        return new JsonResponse($this->view->build($this->me(), $from, $to));
    }

    #[Route('/events', methods: ['POST'])]
    public function create(Request $r): JsonResponse
    {
        $b = $this->body($r);
        [$s, $e, $all] = $this->times($b);
        if (null === $s) {
            return $this->fail('Bitte gib Beginn und Ende an.');
        }
        $kind = \in_array($b['kind'] ?? '', Event::KINDS, true) ? (string) $b['kind'] : 'event';
        $title = trim((string) ($b['title'] ?? ''));
        if ('' === $title) {
            $title = ['event' => 'Neuer Termin', 'task' => 'Neue Aufgabe', 'vac' => 'Urlaub'][$kind];
        }
        $ev = new Event($this->me(), $kind, $title, $s, $e, 'vac' === $kind ? true : $all);
        $this->apply($ev, $b);
        if ('task' === $kind && null !== ($err = $this->linkTask($ev, $b, true))) {
            return $this->fail($err);
        }
        $this->em->persist($ev);
        if ('event' === $kind) {
            $this->setAttendees($ev, $b['with'] ?? []);
        }
        $this->em->flush();
        $warning = 'event' === $kind ? $this->guests($ev, $b, false, $r) : null;

        return new JsonResponse(['id' => $ev->getId(), 'warning' => $warning]);
    }

    /**
     * Gäste aus der Anfrage übernehmen und Einladungen verschicken.
     *
     * @param array<string, mixed> $b
     */
    private function guests(Event $ev, array $b, bool $changed, Request $r): ?string
    {
        if (isset($b['guestAccount'])) {
            $acc = $this->em->find(\App\Entity\MailAccount::class, (int) $b['guestAccount']);
            if (null !== $acc && \in_array($acc, $this->invites->accounts($ev->getOwner()), true)) {
                $ev->setGuestAccount($acc);
            }
        }
        $wanted = \array_key_exists('guests', $b) && \is_array($b['guests'])
            ? array_values(array_map(static fn ($g) => \is_array($g) ? ['email' => (string) ($g['email'] ?? ''), 'name' => (string) ($g['name'] ?? '')] : ['email' => (string) $g], $b['guests']))
            : null;

        return $this->invites->sync($ev, $wanted, $changed, $r->getSchemeAndHttpHost());
    }

    #[Route('/events/{id}', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function update(int $id, Request $r): JsonResponse
    {
        $ev = $this->own($id);
        $b = $this->body($r);
        // Einzelnes Vorkommen einer Serie ändern: als eigener Eintrag abtrennen
        if ('' !== $ev->getRepeat() && 'one' === ($b['scope'] ?? '') && isset($b['occ'])) {
            // Ohne neue Zeit bleibt das Vorkommen an seinem Tag
            $os = new \DateTimeImmutable($b['occ'].' '.$ev->getStartsAt()->format('H:i'));
            $copy = new Event($ev->getOwner(), $ev->getKind(), trim((string) ($b['title'] ?? '')) ?: $ev->getTitle(), $os, $os->modify('+'.($ev->getEndsAt()->getTimestamp() - $ev->getStartsAt()->getTimestamp()).' seconds'), $ev->isAllDay());
            foreach (['location', 'note', 'private', 'free', 'reminder', 'travel', 'buffer', 'tasks'] as $k) {
                $b[$k] ??= match ($k) { 'location' => $ev->getLocation(), 'note' => $ev->getNote(), 'private' => $ev->isPrivate(), 'free' => $ev->isFree(), 'reminder' => $ev->getReminder(), 'travel' => $ev->getTravel(), 'buffer' => $ev->getBuffer(), 'tasks' => $ev->getTasks() };
            }
            $ev->addExdate((string) $b['occ']);
            [$s, $e, $all] = $this->times($b + ['allDay' => $ev->isAllDay()]);
            if (null !== $s) {
                $copy->setTimes($s, $e, $all);
            }
            unset($b['repeat']);
            $this->apply($copy, $b);
            $copy->setTask($ev->getTask());
            $copy->setTaskItems($ev->getTaskItems());
            if ('task' === $copy->getKind() && null !== ($err = $this->linkTask($copy, $b, false))) {
                return $this->fail($err);
            }
            $this->em->persist($copy);
            $this->em->flush();
            // Eingeladene bleiben dabei; bei neuer Zeit wieder offen und mit Hinweis, sonst mit ihrer Antwort
            if ('event' === $copy->getKind()) {
                $prev = $this->em->getRepository(EventAttendee::class)->findBy(['event' => $ev]);
                $ids = \array_key_exists('with', $b) ? $b['with'] : array_map(static fn (EventAttendee $a) => $a->getMember()->getId(), $prev);
                $this->setAttendees($copy, $ids);
                $this->em->flush();
                $occStart = new \DateTimeImmutable($b['occ'].' '.$ev->getStartsAt()->format('H:i'));
                $moved = $occStart != $copy->getStartsAt() || ($ev->getEndsAt()->getTimestamp() - $ev->getStartsAt()->getTimestamp()) !== ($copy->getEndsAt()->getTimestamp() - $copy->getStartsAt()->getTimestamp());
                $status = [];
                foreach ($prev as $a) {
                    $status[$a->getMember()->getId()] = $a->getStatus();
                }
                $atts = $this->em->getRepository(EventAttendee::class)->findBy(['event' => $copy]);
                if ($moved && $atts) {
                    $copy->setChangeNote($occStart->format('Y-m-d') !== $copy->getStartsAt()->format('Y-m-d') ? 'neues Datum' : 'neue Uhrzeit');
                }
                foreach ($atts as $a) {
                    $a->setStatus($moved ? 'open' : ($status[$a->getMember()->getId()] ?? 'open'));
                    $a->setSeen(!$moved);
                }
                $this->em->flush();
            }
            // Gäste: Serie ohne diesen Tag aktualisieren, das abgetrennte Vorkommen als eigene Einladung
            $warning = null;
            if ('event' === $copy->getKind() && $this->invites->guests($ev)) {
                $copy->setGuestAccount($ev->getGuestAccount());
                $guests = $b['guests'] ?? array_map(static fn ($g) => ['email' => $g->getEmail(), 'name' => $g->getName()], $this->invites->guests($ev));
                $warning = $this->invites->sync($ev, null, true, $r->getSchemeAndHttpHost()) ?? $this->guests($copy, ['guests' => $guests], false, $r);
            }

            return new JsonResponse(['id' => $copy->getId(), 'warning' => $warning]);
        }
        $old = [$ev->getStartsAt(), $ev->getEndsAt()];
        $oldInfo = [$ev->getTitle(), $ev->getLocation(), $ev->getRepeat(), $ev->getRepeatUntil()?->format('Y-m-d')];
        if (isset($b['start'])) {
            [$s, $e, $all] = $this->times($b + ['allDay' => $ev->isAllDay()]);
            if (null === $s) {
                return $this->fail('Bitte gib Beginn und Ende an.');
            }
            $ev->setTimes($s, $e, 'vac' === $ev->getKind() ? true : $all);
        }
        if (isset($b['title'])) {
            $ev->setTitle(trim((string) $b['title']) ?: $ev->getTitle());
        }
        $this->apply($ev, $b);
        if ('task' === $ev->getKind() && null !== ($err = $this->linkTask($ev, $b, false))) {
            return $this->fail($err);
        }
        if (\array_key_exists('with', $b) && 'event' === $ev->getKind()) {
            $this->setAttendees($ev, $b['with']);
        }
        // Neue Zeit oder neues Datum: Zusagen zurück auf „offen“, Punkt bis zum Öffnen
        if ($old[0] != $ev->getStartsAt() || $old[1] != $ev->getEndsAt()) {
            $atts = $this->em->getRepository(EventAttendee::class)->findBy(['event' => $ev]);
            if ($atts) {
                $ev->setChangeNote($old[0]->format('Y-m-d') !== $ev->getStartsAt()->format('Y-m-d') ? 'neues Datum' : 'neue Uhrzeit');
                foreach ($atts as $a) {
                    $a->setStatus('open');
                    $a->setSeen(false);
                }
            }
        }
        $ev->touch();
        $this->em->flush();
        $changed = $old[0] != $ev->getStartsAt() || $old[1] != $ev->getEndsAt() || $oldInfo !== [$ev->getTitle(), $ev->getLocation(), $ev->getRepeat(), $ev->getRepeatUntil()?->format('Y-m-d')];
        $warning = 'event' === $ev->getKind() ? $this->guests($ev, $b, $changed, $r) : null;

        return new JsonResponse(['id' => $ev->getId(), 'warning' => $warning]);
    }

    #[Route('/events/{id}', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(int $id, Request $r): JsonResponse
    {
        $ev = $this->own($id);
        $scope = (string) $r->query->get('scope', 'all');
        $occ = $this->date((string) $r->query->get('occ'));
        $hasGuests = [] !== $this->invites->guests($ev);
        if ('' !== $ev->getRepeat() && null !== $occ && 'one' === $scope) {
            $ev->addExdate($occ->format('Y-m-d'));
            if ($hasGuests) {
                $this->em->flush();
                $this->invites->sync($ev, null, true, $r->getSchemeAndHttpHost());
            }
        } elseif ('' !== $ev->getRepeat() && null !== $occ && 'following' === $scope && $occ > $ev->getStartsAt()->setTime(0, 0)) {
            $ev->setRepeatUntil($occ->modify('-1 day'));
            if ($hasGuests) {
                $this->em->flush();
                $this->invites->sync($ev, null, true, $r->getSchemeAndHttpHost());
            }
        } elseif ($hasGuests && $this->em->getRepository(EventAttendee::class)->count(['event' => $ev]) > 0) {
            $this->invites->cancelAll($ev, $r->getSchemeAndHttpHost());
            $ev->cancel();
        } elseif ($hasGuests) {
            $this->invites->cancelAll($ev, $r->getSchemeAndHttpHost());
            $this->em->remove($ev);
        } elseif ($this->em->getRepository(EventAttendee::class)->count(['event' => $ev]) > 0) {
            // Gemeinsamer Termin: bleibt für die Eingeladenen durchgestrichen stehen
            $ev->cancel();
        } else {
            $this->em->remove($ev);
        }
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/events/{id}/rsvp', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function rsvp(int $id, Request $r): JsonResponse
    {
        $a = $this->attendance($id);
        $a->setStatus((string) ($this->body($r)['status'] ?? 'open'));
        $a->setSeen(true);
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/events/{id}/seen', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function seen(int $id): JsonResponse
    {
        $this->attendance($id)->setSeen(true);
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/events/{id}/dismiss', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function dismiss(int $id): JsonResponse
    {
        $this->attendance($id)->dismiss();
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/events/{id}/task', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function task(int $id, Request $r): JsonResponse
    {
        $ev = $this->own($id);
        $b = $this->body($r);
        $occ = (string) ($b['occ'] ?? $ev->getStartsAt()->format('Y-m-d'));
        // Arbeitsblock: Häkchen gehören der Aufgabe (bei Routinen dem Zeitraum des Tages)
        if (null !== ($t = $ev->getTask())) {
            $day = new \DateTimeImmutable($occ);
            $me = $this->me();
            // Nur was die Person abhaken darf (eigene Unteraufgaben, als Verantwortliche alles)
            $items = array_values(array_filter($ev->blockItems($day), static fn ($x) => $t->mayCheck($me, $x['i'])));
            if ('all' === ($b['index'] ?? null)) {
                $to = \in_array(false, array_column($items, 'done'), true);
                if (!$t->getItems() && $t->mayCheck($me, 'all')) {
                    $t->check('all', null, $day, $me);
                }
                foreach ($items as $x) {
                    $t->check($x['i'], $to, $day, $me);
                }
            } elseif (null !== ($x = $ev->blockItems($day)[(int) ($b['index'] ?? -1)] ?? null) && $t->mayCheck($me, $x['i'])) {
                // index = Stelle im Block
                $t->check($x['i'], isset($b['done']) ? (bool) $b['done'] : null, $day, $me);
            }
            $this->em->flush();

            return new JsonResponse(['tasks' => array_map(static fn ($x) => ['t' => $x['t'], 'done' => $x['done'], 'who' => $x['who']], $ev->blockItems($day))]);
        }
        $done = array_map(static fn ($t) => $t['done'], $ev->getTasksFor($occ));
        $i = (int) ($b['index'] ?? -1);
        if ('all' === ($b['index'] ?? null)) {
            $all = !\in_array(false, $done, true);
            $done = array_fill(0, \count($done), !$all);
        } elseif (isset($done[$i])) {
            $done[$i] = (bool) ($b['done'] ?? !$done[$i]);
        }
        $ev->setTaskStateFor($occ, $done);
        $this->em->flush();

        return new JsonResponse(['tasks' => $ev->getTasksFor($occ)]);
    }

    /** Anstehende Erinnerungen der nächsten 24 Stunden (für die Meldung im offenen Browser). */
    #[Route('/reminders', methods: ['GET'])]
    public function reminders(): JsonResponse
    {
        $me = $this->me();
        $now = new \DateTimeImmutable();
        $data = $this->view->build($me, $now->setTime(0, 0), $now->setTime(0, 0)->modify('+3 days'));
        $out = [];
        foreach ($data['events'] as $e) {
            if (!$e['mine'] || $e['busy'] || ($e['cancelled'] ?? false) || 'no' === ($e['myStatus'] ?? null) || null === ($e['reminder'] ?? null) || 'vac' === $e['kind']) {
                continue;
            }
            $start = new \DateTimeImmutable($e['start']);
            // Bei Reisezeit gilt die Erinnerung ab dem Losfahren
            $at = $start->modify('-'.((int) $e['reminder'] + (int) ($e['travel'] ?? 0)).' minutes');
            if ($at >= $now->modify('-2 minutes') && $at <= $now->modify('+24 hours')) {
                $out[] = ['id' => $e['id'], 'occ' => $e['occ'], 'title' => $e['title'], 'at' => $at->format('Y-m-d\TH:i'), 'start' => $e['start'], 'location' => $e['location'] ?? '', 'minutes' => (int) $e['reminder'] + (int) ($e['travel'] ?? 0)];
            }
        }

        return new JsonResponse($out);
    }

    /** Urlaub vorab zählen (für den Dialog). */
    #[Route('/vacation/count', methods: ['GET'])]
    public function vacationCount(Request $r): JsonResponse
    {
        $from = $this->date((string) $r->query->get('from'));
        $to = $this->date((string) $r->query->get('to'));
        if (null === $from || null === $to || $to < $from) {
            return $this->fail('Ungültiger Zeitraum.');
        }

        return new JsonResponse(['perYear' => VacationCounter::count($this->me(), $from, $to, $this->view->state(), $r->query->getBoolean('halfStart'), $r->query->getBoolean('halfEnd')), 'summary' => $this->view->vacationSummary($this->me())]);
    }

    /** Homeoffice für einen Tag ein- oder austragen. */
    #[Route('/workplace', methods: ['POST'])]
    public function workplace(Request $r): JsonResponse
    {
        $me = $this->me();
        $b = $this->body($r);
        $day = $this->date((string) ($b['date'] ?? ''));
        if (null === $day || $day < $this->history->editableFrom()) {
            return $this->fail('Dieser Tag lässt sich nicht mehr ändern.');
        }
        $past = $day < new \DateTimeImmutable('today');
        $wd = ((int) $day->format('N')) - 1;
        if (!\in_array($wd, $me->getWorkdays(), true) || Holidays::isHoliday($day, $this->view->state())) {
            return $this->fail('An diesem Tag ist kein Arbeitstag.');
        }
        $place = 'home' === ($b['place'] ?? '') ? 'home' : 'office';
        $fixed = \in_array($wd, $me->getHomeofficeDays(), true) ? 'home' : 'office';
        $row = $this->em->getRepository(Workplace::class)->findOneBy(['member' => $me, 'day' => $day]);
        // Vergangene Tage stehen immer ausdrücklich da (festgeschrieben), künftige nur als Abweichung
        if ($place === $fixed && !$past) {
            if ($row) {
                $this->em->remove($row);
            }
        } elseif ($row) {
            $row->setPlace($place);
        } else {
            $this->em->persist(new Workplace($me, $day, $place));
        }
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/settings/calendar', methods: ['GET'])]
    public function settings(): JsonResponse
    {
        $me = $this->me();
        $others = array_values(array_filter($this->em->getRepository(Member::class)->findBy([], ['id' => 'ASC']), static fn (Member $m) => $m !== $me));

        return new JsonResponse([
            'showDetails' => $me->isShowDetails(), 'vacationDays' => $me->getVacationDays(), 'carryOver' => $me->getCarryOver(),
            'workdays' => $me->getWorkdays(), 'homeofficeDays' => $me->getHomeofficeDays(), 'color' => $me->getColor(),
            'workStart' => \App\Calendar\Booking::hm($me->getWorkStart()), 'workEnd' => \App\Calendar\Booking::hm($me->getWorkEnd()),
            'private' => $this->em->getRepository(Event::class)->count(['owner' => $me, 'private' => true]),
            'homeYear' => $this->history->homeDaysThisYear($me),
            'others' => array_map(static fn (Member $m) => ['name' => $m->getName(), 'color' => $m->getColor(), 'details' => $m->isShowDetails()], $others),
        ]);
    }

    #[Route('/settings/calendar', methods: ['PUT'])]
    public function settingsUpdate(Request $r): JsonResponse
    {
        $me = $this->me();
        $b = $this->body($r);
        if (\array_key_exists('showDetails', $b)) {
            $me->setShowDetails((bool) $b['showDetails']);
        }
        if (\array_key_exists('vacationDays', $b)) {
            $v = $b['vacationDays'];
            $me->setVacationDays(null === $v || '' === $v ? null : max(0, min(100, (int) $v)));
        }
        if (\array_key_exists('carryOver', $b)) {
            $me->setCarryOver(max(0.0, min(100.0, (float) str_replace(',', '.', (string) $b['carryOver']))));
        }
        if (isset($b['workdays']) || isset($b['homeofficeDays'])) {
            $this->history->fixPast();
        }
        if (isset($b['workdays']) && \is_array($b['workdays'])) {
            $me->setWorkdays(array_values(array_filter(array_map('intval', $b['workdays']), static fn ($d) => $d >= 0 && $d <= 6)));
        }
        if (isset($b['workStart'], $b['workEnd'])) {
            $me->setWorkHours(\App\Calendar\Booking::minutes((string) $b['workStart']), \App\Calendar\Booking::minutes((string) $b['workEnd']));
        }
        if (isset($b['homeofficeDays']) && \is_array($b['homeofficeDays'])) {
            $me->setHomeofficeDays(array_values(array_map('intval', $b['homeofficeDays'])));
        }
        $this->em->flush();

        return $this->settings();
    }

    // ---- Hilfen ----

    /**
     * Arbeitsblock mit einer Aufgabe verknüpfen: vorhandene (taskId) oder, beim Anlegen ohne Aufgabe, eine neue aus Titel und Unteraufgaben.
     * items = gewählte Unteraufgaben (Index; null = alle), newItems = neue Unteraufgaben für Aufgabe und Block.
     *
     * @param array<string, mixed> $b
     */
    private function linkTask(Event $ev, array $b, bool $new): ?string
    {
        $me = $this->me();
        if (isset($b['taskId'])) {
            $t = $this->em->find(Task::class, (int) $b['taskId']);
            if (!$t instanceof Task || ($t->getAssignee() !== $me && !\in_array($me->getId(), array_column($t->getItems(), 'who'), true))) {
                return 'Diese Aufgabe kannst du nicht einplanen.';
            }
            if ($new) {
                $t->addLog('plan', $me, $ev->getStartsAt()->format($ev->isAllDay() ? 'Y-m-d' : 'Y-m-d\TH:i'));
            }
            $ev->setTask($t);
        } elseif ($new && null === $ev->getTask()) {
            $t = new Task($me, $me, $ev->getTitle());
            $rhythm = ['daily' => 'daily', 'weekly' => 'weekly', 'biweekly' => 'weekly', 'monthly' => 'monthly'][$ev->getRepeat()] ?? '';
            $start = $ev->getStartsAt();
            $t->setSchedule('' !== $rhythm ? 'routine' : 'due', $ev->getEndsAt()->setTime(0, 0), $rhythm, match ($rhythm) { 'weekly' => (int) $start->format('N') - 1, 'monthly' => (int) $start->format('j'), default => null });
            $t->setItems(array_map(static fn ($x) => \is_array($x) ? ['t' => (string) ($x['t'] ?? ''), 'done' => (bool) ($x['done'] ?? false)] : ['t' => (string) $x], \is_array($b['tasks'] ?? null) ? $b['tasks'] : []), true);
            $this->em->persist($t);
            $ev->setTask($t);
            $ev->setTasks([]);
        }
        $t = $ev->getTask();
        if (null === $t) {
            return null;
        }
        if (isset($b['title']) && '' !== trim((string) $b['title']) && !isset($b['taskId']) && $t->maySchedule($me)) {
            $t->setTitle((string) $b['title']);
        }
        $ev->setTitle($t->getTitle());
        if (\array_key_exists('items', $b)) {
            $ev->setTaskItems(\is_array($b['items']) ? array_values(array_filter(array_map('intval', $b['items']), static fn ($i) => isset($t->getItems()[$i]))) : null);
        }
        $added = array_values(array_filter(array_map(static fn ($x) => trim((string) $x), \is_array($b['newItems'] ?? null) ? $b['newItems'] : []), static fn ($x) => '' !== $x));
        if ($added) {
            $n = \count($t->getItems());
            $t->setItems([...$t->getItems(), ...array_map(static fn ($x) => ['t' => $x, 'who' => null], $added)]);
            if (null !== $ev->getTaskItems()) {
                $ev->setTaskItems([...$ev->getTaskItems(), ...range($n, $n + \count($added) - 1)]);
            }
        }
        $t->touch();

        return null;
    }

    private function own(int $id): Event
    {
        $ev = $this->em->find(Event::class, $id);
        if (!$ev instanceof Event || $ev->getOwner() !== $this->me()) {
            throw $this->createNotFoundException();
        }

        return $ev;
    }

    private function attendance(int $id): EventAttendee
    {
        $a = $this->em->getRepository(EventAttendee::class)->findOneBy(['event' => $id, 'member' => $this->me()]);

        return $a ?? throw $this->createNotFoundException();
    }

    private function date(string $s): ?\DateTimeImmutable
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($s, 0, 10));

        return false === $d ? null : $d;
    }

    /**
     * @param array<string, mixed> $b
     *
     * @return array{0: ?\DateTimeImmutable, 1: \DateTimeImmutable, 2: bool}
     */
    private function times(array $b): array
    {
        $all = (bool) ($b['allDay'] ?? false);
        $p = static fn ($v) => \is_string($v) ? (\DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', substr($v, 0, 16)) ?: \DateTimeImmutable::createFromFormat('!Y-m-d', substr($v, 0, 10)) ?: null) : null;
        $s = $p($b['start'] ?? null);
        $e = $p($b['end'] ?? null) ?? $s;

        return null === $s || null === $e ? [null, new \DateTimeImmutable(), false] : [$s, $e, $all];
    }

    /** @param array<string, mixed> $b */
    private function apply(Event $ev, array $b): void
    {
        if (isset($b['repeat'])) {
            $ev->setRepeat((string) $b['repeat']);
        }
        if (\array_key_exists('repeatUntil', $b)) {
            $u = \is_string($b['repeatUntil']) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $b['repeatUntil']) : false;
            $ev->setRepeatUntil(false !== $u && '' !== $ev->getRepeat() ? $u : null);
        }
        if (isset($b['location'])) {
            $ev->setLocation(trim((string) $b['location']));
        }
        if (isset($b['note'])) {
            $ev->setNote((string) $b['note']);
        }
        if (\array_key_exists('private', $b)) {
            $ev->setPrivate((bool) $b['private']);
        }
        if (\array_key_exists('free', $b)) {
            $ev->setFree((bool) $b['free']);
        }
        if (\array_key_exists('reminder', $b)) {
            $ev->setReminder(null === $b['reminder'] ? null : max(0, (int) $b['reminder']));
        }
        if (isset($b['travel'])) {
            $ev->setTravel((int) $b['travel']);
        }
        if (isset($b['buffer'])) {
            $ev->setBuffer((int) $b['buffer']);
        }
        if (isset($b['tasks']) && \is_array($b['tasks']) && 'task' === $ev->getKind() && null === $ev->getTask() && null !== $ev->getId()) {
            $ev->setTasks(array_values(array_filter(array_map(static fn ($t) => \is_array($t) ? ['t' => (string) ($t['t'] ?? ''), 'done' => (bool) ($t['done'] ?? false)] : ['t' => (string) $t, 'done' => false], $b['tasks']), static fn ($t) => '' !== trim($t['t']))));
        }
        if ('vac' === $ev->getKind()) {
            $ev->setHalf((bool) ($b['halfStart'] ?? $ev->isHalfStart()), (bool) ($b['halfEnd'] ?? $ev->isHalfEnd()));
            // Die Zahl der Urlaubstage wird beim Eintragen festgehalten (je Jahr); eine eigene Zahl überschreibt sie
            $days = VacationCounter::count($ev->getOwner(), $ev->getStartsAt(), $ev->getEndsAt(), $this->view->state(), $ev->isHalfStart(), $ev->isHalfEnd());
            if (isset($b['vacationOverride']) && is_numeric($b['vacationOverride'])) {
                $y = (int) $ev->getStartsAt()->format('Y');
                $others = array_sum(array_diff_key($days, [$y => 0]));
                $days[$y] = max(0.0, (float) $b['vacationOverride'] - $others);
            }
            $ev->setVacationDays($days);
            $ev->setRepeat('');
            $ev->setPrivate(false);
        }
    }

    /** @param mixed $ids */
    private function setAttendees(Event $ev, mixed $ids): void
    {
        $want = \is_array($ids) ? array_map('intval', $ids) : [];
        $existing = $this->em->getRepository(EventAttendee::class)->findBy(['event' => $ev]);
        foreach ($existing as $a) {
            if (!\in_array($a->getMember()->getId(), $want, true)) {
                $this->em->remove($a);
            }
        }
        $have = array_map(static fn (EventAttendee $a) => $a->getMember()->getId(), $existing);
        foreach ($want as $id) {
            if ($id === $ev->getOwner()->getId() || \in_array($id, $have, true)) {
                continue;
            }
            $m = $this->em->find(Member::class, $id);
            if ($m instanceof Member) {
                $this->em->persist(new EventAttendee($ev, $m));
            }
        }
    }
}
