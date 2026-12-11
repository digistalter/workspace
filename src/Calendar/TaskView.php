<?php

declare(strict_types=1);

namespace App\Calendar;

use App\Entity\Event;
use App\Entity\Member;
use App\Entity\Note;
use App\Entity\NoteShare;
use App\Entity\Task;
use Doctrine\ORM\EntityManagerInterface;

/** Aufgaben für eine Person aufbereiten: Liste, Fälligkeiten und Routinen im Kalender. */
final class TaskView
{
    /** Erledigte Aufgaben bleiben so lange in der Liste */
    private const DONE_DAYS = 30;

    public function __construct(private readonly EntityManagerInterface $em) {}

    /** @return list<Task> Aufgaben, an denen die Person beteiligt ist */
    public function involved(Member $me): array
    {
        $since = new \DateTimeImmutable('-'.self::DONE_DAYS.' days');
        $all = $this->em->getRepository(Task::class)->findBy([], ['id' => 'ASC']);

        return array_values(array_filter($all, static fn (Task $t) => $t->involves($me) && (null === $t->getDoneAt() || $t->getDoneAt() > $since)));
    }

    /** @return list<array<string, mixed>> */
    public function list(Member $me): array
    {
        $tasks = $this->involved($me);
        $blocks = $this->blocks($tasks);

        return array_map(fn (Task $t) => $this->json($t, $me, $blocks[$t->getId()] ?? []), $tasks);
    }

    /**
     * Ungelesene Hinweise für die Meldungen (neu zugeteilt, erledigt).
     *
     * @return list<array{id: int|null, title: string, k: string, by: int|null, byName: string}>
     */
    public function news(Member $me): array
    {
        $out = [];
        foreach ($this->involved($me) as $t) {
            if (null !== ($n = $t->newsFor($me))) {
                $by = null !== $n['by'] ? $this->em->find(Member::class, $n['by']) : null;
                $out[] = ['id' => $t->getId(), 'title' => $t->getTitle(), 'k' => $n['k'], 'by' => $n['by'], 'byName' => null !== $by ? explode(' ', $by->getName())[0] : ''];
            }
        }

        return $out;
    }

    /**
     * @param list<Event> $blocks
     *
     * @return array<string, mixed>
     */
    public function json(Task $t, Member $me, array $blocks): array
    {
        $today = new \DateTimeImmutable('today');
        $now = new \DateTimeImmutable();
        // Eingeplant: ein Block, der noch kommt (oder eine Serie)
        $planned = array_values(array_filter($blocks, static fn (Event $e) => '' !== $e->getRepeat() || $e->getEndsAt() >= $now));
        usort($planned, static fn (Event $a, Event $b) => $a->getStartsAt() <=> $b->getStartsAt());
        $covered = [];
        foreach ($planned as $e) {
            $covered = null === $e->getTaskItems() ? array_keys($t->getItems()) : array_merge($covered, $e->getTaskItems());
            if (null === $e->getTaskItems()) {
                break;
            }
        }
        $next = null;
        $nextAllDay = false;
        foreach ($planned as $e) {
            $s = '' === $e->getRepeat() ? $e->getStartsAt() : (Recurrence::occurrences($e, $today, $today->modify('+60 days'))[0][0] ?? null);
            if (null !== $s && $s >= $today && (null === $next || $s < $next)) {
                $next = $s;
                $nextAllDay = $e->isAllDay();
            }
        }
        $done = $t->isDoneFor();
        $staleDays = 'open' === $t->getMode() && !$done ? (int) $t->getTouchedAt()->diff($now)->days : 0;

        return [
            'id' => $t->getId(), 'title' => $t->getTitle(), 'note' => $t->getNote(), 'mode' => $t->getMode(), 'spent' => $t->spentTotal(),
            'due' => $t->getDue()?->format('Y-m-d'), 'rhythm' => $t->getRhythm(), 'rday' => $t->getRday(),
            'owner' => $t->getOwner()->getId(), 'assignee' => $t->getAssignee()->getId(),
            'items' => array_map(static fn (array $x, int $i) => $x + ['planned' => \in_array($i, $covered, true)], $t->itemsFor(), array_keys($t->getItems())),
            'done' => $done, 'doneAt' => $t->getDoneAt()?->format('Y-m-d'),
            'planned' => [] !== $planned, 'next' => $next?->format($nextAllDay ? 'Y-m-d' : 'Y-m-d\TH:i'),
            'late' => 'due' === $t->getMode() && !$done && $t->getDue() < $today,
            'stale' => $staleDays >= Task::STALE_DAYS ? intdiv($staleDays, 7) : null,
            'unseen' => $t->newsFor($me),
            'canSchedule' => $t->maySchedule($me),
            'blocks' => array_map(static fn (Event $e) => ['id' => $e->getId(), 'start' => $e->getStartsAt()->format($e->isAllDay() ? 'Y-m-d' : 'Y-m-d\TH:i'),
                'end' => $e->getEndsAt()->format($e->isAllDay() ? 'Y-m-d' : 'Y-m-d\TH:i'), 'allDay' => $e->isAllDay(), 'repeat' => '' !== $e->getRepeat(), 'mine' => $e->getOwner() === $me,
                'items' => $e->getTaskItems()], $planned),
            'notes' => array_map(fn (Note $n) => $this->noteRef($n, $me), $t->getNotes()),
            'log' => $t->getLog(),
            'canEdit' => $t->getOwner() === $me || $t->getAssignee() === $me,
            'canDelete' => $t->getOwner() === $me,
        ];
    }

    /**
     * Angehängte Notiz: Titel nur, wenn ich sie sehen darf.
     *
     * @return array{id: int|null, title: string, updatedAt: string|null, visible: bool}
     */
    public function noteRef(Note $n, Member $me): array
    {
        $ok = $n->getOwner() === $me || $n->isSharedAll() || null !== $this->em->getRepository(NoteShare::class)->findOneBy(['note' => $n, 'member' => $me]);

        return $ok
            ? ['id' => $n->getId(), 'title' => $n->getTitle(), 'updatedAt' => $n->getUpdatedAt()->format('Y-m-d'), 'visible' => true]
            : ['id' => $n->getId(), 'title' => '', 'updatedAt' => null, 'visible' => false];
    }

    /**
     * Arbeitsblöcke je Aufgabe.
     *
     * @param list<Task> $tasks
     *
     * @return array<int, list<Event>>
     */
    public function blocks(array $tasks): array
    {
        if (!$tasks) {
            return [];
        }
        $out = [];
        foreach ($this->em->getRepository(Event::class)->findBy(['task' => $tasks, 'cancelledAt' => null]) as $e) {
            $out[$e->getTask()?->getId() ?? 0][] = $e;
        }

        return $out;
    }

    /**
     * Für den Kalender: eigene Fälligkeiten und Routinen im Zeitraum.
     *
     * @return array{due: list<array<string, mixed>>, routines: list<array<string, mixed>>}
     */
    public function calendar(Member $me, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $today = new \DateTimeImmutable('today');
        $due = [];
        $routines = [];
        foreach ($this->involved($me) as $t) {
            $mine = $t->getAssignee() === $me || \in_array($me->getId(), array_column($t->getItems(), 'who'), true);
            if (!$mine) {
                continue;
            }
            if ('due' === $t->getMode() && null !== $t->getDue() && $t->getDue() >= $from && $t->getDue() < $to) {
                $done = $t->isDoneFor();
                $due[] = ['id' => $t->getId(), 'title' => $t->getTitle(), 'date' => $t->getDue()->format('Y-m-d'), 'done' => $done, 'late' => !$done && $t->getDue() < $today];
            }
            if ('routine' === $t->getMode() && $t->getAssignee() === $me) {
                foreach ($t->routineDays($from, $to, $me->getWorkdays()) as $d) {
                    $routines[] = ['id' => $t->getId(), 'title' => $t->getTitle(), 'date' => $d->format('Y-m-d'), 'rhythm' => $t->getRhythm(),
                        'done' => $t->isDoneFor($d), 'items' => $t->itemsFor($d)];
                }
            }
        }

        return ['due' => $due, 'routines' => $routines];
    }
}
