<?php

declare(strict_types=1);

namespace App\Calendar;

use App\Entity\BlockTask;
use App\Entity\Member;
use App\Entity\Note;
use App\Entity\NoteShare;
use App\Entity\Task;
use Doctrine\ORM\EntityManagerInterface;

/** Aufgaben für eine Person aufbereiten: Liste, Fälligkeiten im Kalender. */
final class TaskView
{
    /** Erledigte Aufgaben bleiben so lange in der Liste */
    private const DONE_DAYS = 30;

    public function __construct(private readonly EntityManagerInterface $em, private readonly Blocks $blocks) {}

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
        $blocks = $this->blocks->ofTasks($tasks);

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
     * @param list<BlockTask> $picks Einträge in Arbeitsblöcken
     *
     * @return array<string, mixed>
     */
    public function json(Task $t, Member $me, array $picks): array
    {
        $today = new \DateTimeImmutable('today');
        $now = new \DateTimeImmutable();
        // Eingeplant: kommende Termine von Blöcken, in denen die Aufgabe steht
        $planned = [];
        foreach ($picks as $p) {
            $e = $p->getEvent();
            if ('' === $e->getRepeat()) {
                $start = $e->getEndsAt() >= $now ? $e->getStartsAt() : null;
            } elseif (null !== $p->getOcc()) {
                $start = $p->getOcc() >= $today ? new \DateTimeImmutable($p->getOcc()->format('Y-m-d').' '.$e->getStartsAt()->format('H:i')) : null;
            } else {
                $start = Recurrence::occurrences($e, $today, $today->modify('+60 days'))[0][0] ?? null;
            }
            if (null !== $start) {
                $planned[] = ['id' => $e->getId(), 'start' => $start->format($e->isAllDay() ? 'Y-m-d' : 'Y-m-d\TH:i'), 'allDay' => $e->isAllDay(),
                    'mine' => $e->getOwner() === $me, 'who' => $e->getOwner()->getId(), 'steps' => $p->getSteps()];
            }
        }
        usort($planned, static fn ($a, $b) => $a['start'] <=> $b['start']);
        $done = $t->isDone();
        $staleDays = 'open' === $t->getMode() && !$done ? (int) $t->getTouchedAt()->diff($now)->days : 0;

        return [
            'id' => $t->getId(), 'title' => $t->getTitle(), 'note' => $t->getNote(), 'mode' => $t->getMode(), 'spent' => $t->spentTotal(),
            'due' => $t->getDue()?->format('Y-m-d'),
            'owner' => $t->getOwner()->getId(), 'assignee' => $t->getAssignee()->getId(), 'accepted' => $t->isAccepted(),
            'items' => $t->getItems(),
            'done' => $done, 'doneAt' => $t->getDoneAt()?->format('Y-m-d'),
            'late' => 'due' === $t->getMode() && !$done && $t->getDue() < $today,
            'stale' => $staleDays >= Task::STALE_DAYS ? intdiv($staleDays, 7) : null,
            'unseen' => $t->newsFor($me),
            'canSchedule' => $t->maySchedule($me),
            'blocks' => $planned,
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
     * Für den Kalender: eigene Fälligkeiten im Zeitraum.
     *
     * @return array{due: list<array<string, mixed>>}
     */
    public function calendar(Member $me, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $today = new \DateTimeImmutable('today');
        $due = [];
        foreach ($this->involved($me) as $t) {
            $mine = $t->getAssignee() === $me || \in_array($me->getId(), array_column($t->getItems(), 'who'), true);
            if ($mine && 'due' === $t->getMode() && null !== $t->getDue() && $t->getDue() >= $from && $t->getDue() < $to) {
                $done = $t->isDone();
                $due[] = ['id' => $t->getId(), 'title' => $t->getTitle(), 'date' => $t->getDue()->format('Y-m-d'), 'done' => $done, 'late' => !$done && $t->getDue() < $today];
            }
        }

        return ['due' => $due];
    }
}
