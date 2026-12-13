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

    /** Steht die Aufgabe in meinem Backlog? Offen, mir zugeteilt und angenommen */
    public static function inBacklog(Task $t, Member $me): bool
    {
        return !$t->isDone() && $t->getAssignee() === $me && $t->isAccepted();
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
     * Für den Kalender: die gewählten Aufgaben und die Punkte zum Zählen (erledigt/gesamt).
     *
     * @param list<BlockTask> $picks
     *
     * @return array{picks: list<array{task: int|null, title: string, done: bool}>, tasks: list<array{t: string, done: bool}>}
     */
    public static function json(array $picks): array
    {
        $out = [];
        $flat = [];
        foreach ($picks as $p) {
            $t = $p->getTask();
            $out[] = ['task' => $t->getId(), 'title' => $t->getTitle(), 'done' => $t->isDone()];
            $flat[] = ['t' => $t->getTitle(), 'done' => $t->isDone()];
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
     * @param mixed $picks list<int|array{task: int}>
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
            $had[(int) $p->getTask()->getId()] = true;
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

    /** Im Block abhaken */
    public function check(Event $e, string $occ, int $task, Member $me, ?bool $value = null): bool
    {
        foreach ($this->forOcc($e, $occ) as $p) {
            $t = $p->getTask();
            if ($t->getId() === $task && $t->mayCheck($me)) {
                $t->check($value, $me);

                return true;
            }
        }

        return false;
    }

    /** Serie wird an einem Termin abgetrennt: dessen Auswahl wandert mit */
    public function moveOcc(Event $from, string $occ, Event $to): void
    {
        foreach ($this->forOcc($from, $occ) as $p) {
            $this->em->persist(new BlockTask($to, $p->getTask()));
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
