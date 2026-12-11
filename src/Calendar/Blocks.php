<?php

declare(strict_types=1);

namespace App\Calendar;

use App\Entity\BlockTask;
use App\Entity\Event;
use App\Entity\Member;
use App\Entity\Task;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Arbeitsblöcke und ihre Aufgaben: was eine Person aus ihrem Backlog in einen Block nimmt,
 * wie es im Kalender erscheint und wie dort abgehakt wird.
 */
final class Blocks
{
    /** @var array<int, list<BlockTask>> */
    private array $cache = [];

    public function __construct(private readonly EntityManagerInterface $em) {}

    /**
     * Schritte, die ich in einen Block nehmen kann: meine eigenen (angenommen) und die ohne Person,
     * wenn die Aufgabe mir gehört und angenommen ist.
     *
     * @return list<int>
     */
    public static function myStepIds(Task $t, Member $me): array
    {
        $mineTask = $t->getAssignee() === $me && $t->isAccepted();
        $out = [];
        foreach ($t->getItems() as $x) {
            if (($x['who'] === $me->getId() && $x['ok']) || (null === $x['who'] && $mineTask)) {
                $out[] = $x['id'];
            }
        }

        return $out;
    }

    /** Steht die Aufgabe (oder ein Schritt davon) in meinem Backlog? */
    public static function inBacklog(Task $t, Member $me): bool
    {
        if ($t->isDone()) {
            return false;
        }
        if ([] === $t->getItems()) {
            return $t->getAssignee() === $me && $t->isAccepted();
        }
        $open = array_column(array_filter($t->getItems(), static fn ($x) => !$x['done']), 'id');

        return [] !== array_intersect($open, self::myStepIds($t, $me));
    }

    /**
     * Auswahl mehrerer Blöcke auf einmal laden.
     *
     * @param list<Event> $events
     */
    public function preload(array $events): void
    {
        $ids = array_values(array_filter(array_map(static fn (Event $e) => 'task' === $e->getKind() ? $e->getId() : null, $events)));
        $ids = array_values(array_diff($ids, array_keys($this->cache)));
        if (!$ids) {
            return;
        }
        foreach ($ids as $id) {
            $this->cache[$id] = [];
        }
        foreach ($this->em->getRepository(BlockTask::class)->findBy(['event' => $ids], ['id' => 'ASC']) as $p) {
            $this->cache[(int) $p->getEvent()->getId()][] = $p;
        }
    }

    /** @return list<BlockTask> alle Einträge eines Blocks (alle Termine) */
    public function all(Event $e): array
    {
        if (null === $e->getId()) {
            return [];
        }
        $this->preload([$e]);

        return $this->cache[$e->getId()] ?? [];
    }

    /** @return list<BlockTask> Auswahl für einen Termin; ohne eigene Auswahl gilt die für die ganze Serie */
    public function forOcc(Event $e, string $occ): array
    {
        $all = $this->all($e);
        $day = array_values(array_filter($all, static fn (BlockTask $p) => $p->getOcc()?->format('Y-m-d') === $occ));

        return $day ?: array_values(array_filter($all, static fn (BlockTask $p) => null === $p->getOcc()));
    }

    /**
     * Für den Kalender: die gewählten Aufgaben mit Schritten und die einzelnen Punkte zum Zählen (erledigt/gesamt).
     *
     * @param list<BlockTask> $picks
     *
     * @return array{picks: list<array<string, mixed>>, tasks: list<array{t: string, done: bool, who: int|null}>}
     */
    public static function json(array $picks): array
    {
        $out = [];
        $flat = [];
        foreach ($picks as $p) {
            $t = $p->getTask();
            if ([] === $t->getItems()) {
                $out[] = ['task' => $t->getId(), 'title' => $t->getTitle(), 'done' => $t->isDone(), 'steps' => []];
                $flat[] = ['t' => $t->getTitle(), 'done' => $t->isDone(), 'who' => null];
                continue;
            }
            $steps = $p->stepItems();
            if (!$steps) {
                continue;
            }
            $out[] = ['task' => $t->getId(), 'title' => $t->getTitle(), 'done' => !\in_array(false, array_column($steps, 'done'), true),
                'steps' => array_map(static fn ($x) => ['id' => $x['id'], 't' => $x['t'], 'done' => $x['done'], 'who' => $x['who']], $steps)];
            foreach ($steps as $x) {
                $flat[] = ['t' => $x['t'], 'done' => $x['done'], 'who' => $x['who']];
            }
        }

        return ['picks' => $out, 'tasks' => $flat];
    }

    /** Schlüssel für die Auswahl: bei Serien der Termin, sonst der Block selbst */
    public static function occKey(Event $e, ?string $occ): ?\DateTimeImmutable
    {
        return '' !== $e->getRepeat() && null !== $occ && '' !== $occ ? (\DateTimeImmutable::createFromFormat('!Y-m-d', $occ) ?: null) : null;
    }

    /**
     * Auswahl eines Blocks (für einen Termin) ersetzen. Erlaubt ist, was im eigenen Backlog steht;
     * was schon im Block war, darf bleiben, auch wenn es inzwischen erledigt ist.
     *
     * @param mixed $picks list<array{task: int, steps?: list<int>|null}>
     */
    public function set(Event $e, ?string $occ, mixed $picks, Member $me): void
    {
        if (!\is_array($picks) || 'task' !== $e->getKind()) {
            return;
        }
        $key = self::occKey($e, $occ);
        $keyStr = $key?->format('Y-m-d');
        $before = null === $e->getId() ? [] : (null !== $keyStr && '' !== $e->getRepeat() ? $this->forOcc($e, $keyStr) : array_values(array_filter($this->all($e), static fn (BlockTask $p) => $p->getOcc()?->format('Y-m-d') === $keyStr)));
        $had = [];
        foreach ($before as $p) {
            $had[(int) $p->getTask()->getId()] = $p->getSteps() ?? [];
        }
        // Bisherige Auswahl dieses Termins entfernen (die der ganzen Serie bleibt für die anderen Termine)
        foreach ($this->all($e) as $p) {
            if ($p->getOcc()?->format('Y-m-d') === $keyStr) {
                $this->em->remove($p);
            }
        }
        $new = [];
        $seen = [];
        foreach ($picks as $x) {
            $id = (int) (\is_array($x) ? ($x['task'] ?? 0) : $x);
            $t = $id > 0 && !isset($seen[$id]) ? $this->em->find(Task::class, $id) : null;
            if (!$t instanceof Task) {
                continue;
            }
            $seen[$id] = true;
            $kept = isset($had[$id]);
            if (!$kept && !self::inBacklog($t, $me)) {
                continue;
            }
            $p = new BlockTask($e, $t, $key);
            if ([] !== $t->getItems()) {
                $allowed = array_values(array_unique([...self::myStepIds($t, $me), ...($had[$id] ?? [])]));
                $want = \is_array($x) && \is_array($x['steps'] ?? null) ? array_map('intval', $x['steps']) : self::openSteps($t, $me);
                $steps = array_values(array_intersect($want, $allowed));
                if (!$steps) {
                    continue;
                }
                $p->setSteps($steps);
            }
            if (!$kept) {
                $t->addLog('plan', $me, $e->getStartsAt()->format($e->isAllDay() ? 'Y-m-d' : 'Y-m-d\TH:i'));
            }
            $this->em->persist($p);
            $new[] = $p;
        }
        if (null !== $e->getId()) {
            $this->cache[$e->getId()] = [...array_values(array_filter($this->all($e), static fn (BlockTask $p) => $p->getOcc()?->format('Y-m-d') !== $keyStr)), ...$new];
        }
    }

    /** @return list<int> meine offenen Schritte (vorausgewählt beim Hinzufügen) */
    public static function openSteps(Task $t, Member $me): array
    {
        $mine = self::myStepIds($t, $me);

        return array_values(array_map(static fn ($x) => $x['id'], array_filter($t->getItems(), static fn ($x) => !$x['done'] && \in_array($x['id'], $mine, true))));
    }

    /** Im Block abhaken: eine Aufgabe ohne Schritte oder einen gewählten Schritt */
    public function check(Event $e, string $occ, int $task, ?int $step, Member $me, ?bool $value = null): bool
    {
        foreach ($this->forOcc($e, $occ) as $p) {
            $t = $p->getTask();
            if ($t->getId() !== $task) {
                continue;
            }
            if (null === $step) {
                if ([] !== $t->getItems() || !$t->mayCheck($me, 'all')) {
                    return false;
                }
                $t->check('all', $value, $me);

                return true;
            }
            $i = $t->stepIndex($step);
            if (null === $i || !\in_array($step, $p->getSteps() ?? [], true) || !$t->mayCheck($me, $i)) {
                return false;
            }
            $t->check($i, $value, $me);

            return true;
        }

        return false;
    }

    /** Serie wird an einem Termin abgetrennt: dessen Auswahl wandert mit */
    public function moveOcc(Event $from, string $occ, Event $to): void
    {
        foreach ($this->forOcc($from, $occ) as $p) {
            $copy = new BlockTask($to, $p->getTask());
            $copy->setSteps($p->getSteps());
            $this->em->persist($copy);
            if (null !== $p->getOcc()) {
                $this->em->remove($p);
            }
        }
        unset($this->cache[(int) $from->getId()], $this->cache[(int) $to->getId()]);
    }

    /**
     * Blöcke je Aufgabe (nicht abgesagt).
     *
     * @param list<Task> $tasks
     *
     * @return array<int, list<BlockTask>>
     */
    public function ofTasks(array $tasks): array
    {
        if (!$tasks) {
            return [];
        }
        $out = [];
        $rows = $this->em->createQuery('SELECT p, e FROM '.BlockTask::class.' p JOIN p.event e WHERE p.task IN (:t) AND e.cancelledAt IS NULL')
            ->setParameter('t', $tasks)->getResult();
        foreach ($rows as $p) {
            /** @var BlockTask $p */
            $out[(int) $p->getTask()->getId()][] = $p;
        }

        return $out;
    }
}
