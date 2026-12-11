<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Eine Aufgabe: was zu tun ist, wer verantwortlich ist und bis wann.
 * Drei Arten: mit Fälligkeit („due“), ohne Datum („open“) oder als Routine mit Rhythmus („routine“).
 * Wann daran gearbeitet wird, steht in Arbeitsblöcken (Kalendereinträge der Art „task“, die auf die Aufgabe zeigen).
 */
#[ORM\Entity]
#[ORM\Table(name: 'tasks')]
class Task
{
    public const MODES = ['due', 'open', 'routine'];
    public const RHYTHMS = ['daily', 'weekly', 'monthly'];
    /** Ohne Datum: ab so vielen Tagen ohne Bewegung ein sanfter Hinweis */
    public const STALE_DAYS = 28;

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    /** Wer die Aufgabe angelegt (vergeben) hat */
    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Member $owner;

    /** Wer verantwortlich ist */
    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Member $assignee;

    #[ORM\Column(length: 200)]
    private string $title;

    #[ORM\Column(type: Types::TEXT, options: ['default' => ''])]
    private string $note = '';

    #[ORM\Column(length: 10)]
    private string $mode = 'open';

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $due = null;

    /** Routine: daily, weekly, monthly */
    #[ORM\Column(length: 10, options: ['default' => ''])]
    private string $rhythm = '';

    /** Routine: fester Tag (Woche: 0 = Montag … 6 = Sonntag; Monat: 1–31); null = erster Arbeitstag des Zeitraums */
    #[ORM\Column(nullable: true)]
    private ?int $rday = null;

    /** @var list<array{t: string, who: int|null, done: bool, min?: int|null}> Unteraufgaben, je mit gearbeiteter Zeit in Minuten */
    #[ORM\Column(type: Types::JSON)]
    private array $items = [];

    /** Gearbeitete Zeit in Minuten, solange es keine Unteraufgaben gibt */
    #[ORM\Column(nullable: true)]
    private ?int $spent = null;

    /** Erledigt (nur ohne Unteraufgaben; mit Unteraufgaben zählen deren Häkchen) */
    #[ORM\Column(options: ['default' => false])]
    private bool $done = false;

    /** @var array<string, list<bool>> Routine: Häkchen je Zeitraum (z. B. „2026-W51“); ohne Unteraufgaben ein einzelnes */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $periods = null;

    /**
     * Ungelesene Hinweise je Person (Mitglieds-ID): „new“ = neu zugeteilt, „done“ = von jemand anderem erledigt,
     * „back“ = zurück, weil die verantwortliche Person den Workspace verlassen hat.
     *
     * @var array<string, array{k: string, by: int|null}>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $news = [];

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** Letzte Bewegung (Änderung oder Häkchen), für den Hinweis bei Aufgaben ohne Datum */
    #[ORM\Column]
    private \DateTimeImmutable $touchedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $doneAt = null;

    /** @var list<array{k: string, by: int|null, at: string, t?: string, to?: int}>|null Verlauf, neueste zuerst */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $log = null;

    /** @var Collection<int, Note> angehängte Notizen */
    #[ORM\ManyToMany(targetEntity: Note::class)]
    #[ORM\JoinTable(name: 'task_notes')]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(onDelete: 'CASCADE')]
    private Collection $notes;

    /** So viele Einträge bleiben im Verlauf */
    private const LOG_MAX = 40;

    public function __construct(Member $owner, Member $assignee, string $title)
    {
        $this->owner = $owner;
        $this->assignee = $assignee;
        $this->setTitle($title);
        $this->createdAt = $this->touchedAt = new \DateTimeImmutable();
        $this->notes = new ArrayCollection();
        $this->notify($assignee, 'new', $owner);
        $this->addLog('new', $owner, '', $assignee);
    }

    /** Eintrag im Verlauf: new (angelegt), assign (vergeben), step (Schritt erledigt), done, reopen, plan (eingeplant), note (Notiz angehängt) */
    public function addLog(string $kind, ?Member $by, string $text = '', ?Member $to = null): void
    {
        $e = ['k' => $kind, 'by' => $by?->getId(), 'at' => (new \DateTimeImmutable())->format(DATE_ATOM)];
        if ('' !== $text) {
            $e['t'] = mb_substr($text, 0, 200);
        }
        if (null !== $to) {
            $e['to'] = $to->getId();
        }
        $this->log = \array_slice([$e, ...($this->log ?? [])], 0, self::LOG_MAX);
    }

    /** @return list<array{k: string, by: int|null, at: string, t?: string, to?: int}> */
    public function getLog(): array { return $this->log ?? []; }

    /** @return list<Note> */
    public function getNotes(): array { return array_values($this->notes->toArray()); }

    public function attach(Note $n, Member $by): void
    {
        if (!$this->notes->contains($n)) {
            $this->notes->add($n);
            $this->addLog('note', $by, $n->getTitle());
            $this->touch();
        }
    }

    public function detach(Note $n): void { $this->notes->removeElement($n); }

    public function getId(): ?int { return $this->id; }
    public function getOwner(): Member { return $this->owner; }
    public function getAssignee(): Member { return $this->assignee; }
    public function setAssignee(Member $m, ?Member $by = null): void
    {
        if ($m !== $this->assignee) {
            unset($this->news[(string) $this->assignee->getId()]);
            $this->assignee = $m;
            $this->notify($m, 'new', $by ?? $this->owner);
            $this->addLog('assign', $by ?? $this->owner, '', $m);
        }
    }

    /** Vergebende Person (wenn jemand den Workspace verlässt) */
    public function setOwner(Member $m): void { $this->owner = $m; }
    public function getTitle(): string { return $this->title; }
    public function setTitle(string $t): void { $this->title = mb_substr(trim($t), 0, 200) ?: 'Neue Aufgabe'; }
    public function getNote(): string { return $this->note; }
    public function setNote(string $n): void { $this->note = $n; }
    public function getMode(): string { return $this->mode; }
    public function getDue(): ?\DateTimeImmutable { return $this->due; }
    public function getRhythm(): string { return $this->rhythm; }
    public function getRday(): ?int { return $this->rday; }

    /** Hinweis für eine Person hinterlegen (nicht für die, die es selbst getan hat) */
    public function notify(Member $m, string $kind, ?Member $by): void
    {
        if ($m !== $by && null !== $m->getId()) {
            $this->news[(string) $m->getId()] = ['k' => $kind, 'by' => $by?->getId()];
        }
    }

    /** @return array{k: string, by: int|null}|null */
    public function newsFor(Member $m): ?array { return $this->news[(string) $m->getId()] ?? null; }

    public function markSeen(Member $m): void { unset($this->news[(string) $m->getId()]); }

    /** Darf die Person abhaken? Vergebende und Verantwortliche alles, sonst nur die eigenen Unteraufgaben */
    public function mayCheck(Member $m, int|string $index): bool
    {
        if ($m === $this->owner || $m === $this->assignee) {
            return true;
        }

        return 'all' !== $index && ($this->items[(int) $index]['who'] ?? null) === $m->getId();
    }

    /** Termine, Art und Zuteilung bestimmt nur, wer vergeben hat */
    public function maySchedule(Member $m): bool { return $m === $this->owner; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getTouchedAt(): \DateTimeImmutable { return $this->touchedAt; }
    public function getDoneAt(): ?\DateTimeImmutable { return $this->doneAt; }
    public function touch(): void { $this->touchedAt = new \DateTimeImmutable(); }

    /** Art und Zeitangabe zusammen setzen, damit nichts Widersprüchliches stehen bleibt */
    public function setSchedule(string $mode, ?\DateTimeImmutable $due, string $rhythm = '', ?int $rday = null): void
    {
        $this->mode = \in_array($mode, self::MODES, true) ? $mode : 'open';
        if ('due' === $this->mode && null === $due) {
            $this->mode = 'open';
        }
        $this->due = 'due' === $this->mode ? $due : null;
        $this->rhythm = 'routine' === $this->mode ? (\in_array($rhythm, self::RHYTHMS, true) ? $rhythm : 'weekly') : '';
        $this->rday = match ($this->rhythm) {
            'weekly' => null === $rday ? null : max(0, min(6, $rday)),
            'monthly' => null === $rday ? null : max(1, min(31, $rday)),
            default => null,
        };
    }

    /** @return list<array{t: string, who: int|null, done: bool}> */
    public function getItems(): array { return $this->items; }

    /** Minuten aus einer Eingabe: leer = keine Angabe, sonst 0 bis 100 Stunden */
    public static function minutes(mixed $v): ?int
    {
        return null === $v || '' === $v ? null : max(0, min(6000, (int) $v));
    }

    /** Eigene Angabe (nur ohne Unteraufgaben) */
    public function getSpent(): ?int { return $this->spent; }
    public function setSpent(mixed $m): void { $this->spent = self::minutes($m); }

    /** Gearbeitete Zeit insgesamt: ohne Unteraufgaben die eigene Angabe, sonst die Summe der Unteraufgaben */
    public function spentTotal(): ?int
    {
        if ([] === $this->items) {
            return $this->spent;
        }
        $mins = array_filter(array_column($this->items, 'min'), static fn ($m) => null !== $m);

        return [] === $mins ? null : (int) array_sum($mins);
    }

    /**
     * Unteraufgaben setzen. Häkchen kommen aus dem bisherigen Stand (nach Text), damit gleichzeitiges Abhaken
     * durch andere beim Speichern nicht verloren geht; nur mit $withState aus den übergebenen Daten.
     *
     * Gearbeitete Zeit (min) kommt aus den übergebenen Daten, sonst bleibt die bisherige (nach Text).
     *
     * @param list<array{t?: mixed, who?: mixed, done?: mixed, min?: mixed}> $items
     */
    public function setItems(array $items, bool $withState = false): void
    {
        $old = $this->items;
        $was = [];
        $wasMin = [];
        foreach ($old as $o) {
            $was[$o['t']][] = $o['done'];
            $wasMin[$o['t']][] = $o['min'] ?? null;
        }
        $this->items = array_values(array_filter(array_map(static function ($x) use (&$was, &$wasMin, $withState) {
            $t = mb_substr(trim((string) ($x['t'] ?? '')), 0, 200);
            $oldMin = isset($wasMin[$t]) && [] !== $wasMin[$t] ? array_shift($wasMin[$t]) : null;

            return [
                't' => $t,
                'who' => isset($x['who']) ? (int) $x['who'] : null,
                'done' => $withState ? (bool) ($x['done'] ?? false) : (bool) (isset($was[$t]) && [] !== $was[$t] ? array_shift($was[$t]) : false),
                'min' => \array_key_exists('min', $x) ? self::minutes($x['min']) : $oldMin,
            ];
        }, $items), static fn ($x) => '' !== $x['t']));
        // Erste Unteraufgabe übernimmt den Aufwand, der bisher an der Aufgabe stand
        if ([] === $old && [] !== $this->items && null !== $this->spent) {
            $this->items[0]['min'] ??= $this->spent;
            $this->spent = null;
        }
        // Routine: Häkchen der Zeiträume folgen den Unteraufgaben (nach Text), damit Umsortieren nichts verschiebt
        if (null !== $this->periods && array_column($old, 't') !== array_column($this->items, 't')) {
            foreach ($this->periods as $k => $state) {
                $byText = [];
                foreach ($old as $i => $o) {
                    $byText[$o['t']] = (bool) ($state[$i] ?? false);
                }
                $this->periods[$k] = array_map(static fn ($x) => $byText[$x['t']] ?? false, $this->items);
            }
        }
        $this->syncDone();
    }

    /** Schlüssel des Zeitraums einer Routine, in dem ein Tag liegt */
    public function periodOf(\DateTimeImmutable $d): string
    {
        return match ($this->rhythm) {
            'daily' => $d->format('Y-m-d'),
            'monthly' => $d->format('Y-m'),
            default => $d->format('o-\WW'),
        };
    }

    /**
     * Unteraufgaben mit ihrem Stand; bei Routinen für den Zeitraum des Tages.
     *
     * @return list<array{t: string, who: int|null, done: bool}>
     */
    public function itemsFor(?\DateTimeImmutable $day = null): array
    {
        if ('routine' !== $this->mode) {
            return $this->items;
        }
        $state = ($this->periods ?? [])[$this->periodOf($day ?? new \DateTimeImmutable('today'))] ?? [];

        return array_map(static fn (array $x, int $i) => ['t' => $x['t'], 'who' => $x['who'], 'done' => (bool) ($state[$i] ?? false)], $this->items, array_keys($this->items));
    }

    public function isDoneFor(?\DateTimeImmutable $day = null): bool
    {
        if ('routine' === $this->mode) {
            $state = ($this->periods ?? [])[$this->periodOf($day ?? new \DateTimeImmutable('today'))] ?? [];

            return [] === $this->items ? (bool) ($state[0] ?? false) : !\in_array(false, array_map(static fn ($i) => (bool) ($state[$i] ?? false), array_keys($this->items)), true);
        }

        return [] === $this->items ? $this->done : !\in_array(false, array_column($this->items, 'done'), true);
    }

    /**
     * Häkchen setzen: eine Unteraufgabe (Index) oder alles ('all'); null = umschalten.
     */
    public function check(int|string $index, ?bool $value = null, ?\DateTimeImmutable $day = null, ?Member $by = null): void
    {
        $this->touch();
        $wasDone = 'routine' !== $this->mode && $this->isDoneFor();
        if ('routine' === $this->mode) {
            $key = $this->periodOf($day ?? new \DateTimeImmutable('today'));
            $state = ($this->periods ?? [])[$key] ?? [];
            $n = max(1, \count($this->items));
            $state = array_map(static fn ($i) => (bool) ($state[$i] ?? false), range(0, $n - 1));
            if ('all' === $index) {
                $state = array_fill(0, $n, $value ?? \in_array(false, $state, true));
            } elseif (isset($state[(int) $index])) {
                $state[(int) $index] = $value ?? !$state[(int) $index];
            }
            $p = $this->periods ?? [];
            $p[$key] = $state;
            // Nur die letzten Zeiträume aufheben
            ksort($p);
            $this->periods = \array_slice($p, -60, null, true);

            return;
        }
        $stepWas = 'all' !== $index && isset($this->items[(int) $index]) ? $this->items[(int) $index]['done'] : null;
        if ([] === $this->items) {
            $this->done = $value ?? !$this->done;
        } elseif ('all' === $index) {
            $to = $value ?? !$this->isDoneFor();
            foreach ($this->items as $i => $x) {
                $this->items[$i]['done'] = $to;
            }
        } elseif (isset($this->items[(int) $index])) {
            $this->items[(int) $index]['done'] = $value ?? !$this->items[(int) $index]['done'];
        }
        $this->syncDone();
        if (!$wasDone && $this->isDoneFor()) {
            $this->addLog('done', $by);
        } elseif ($wasDone && !$this->isDoneFor()) {
            $this->addLog('reopen', $by);
        } elseif (false === $stepWas && $this->items[(int) $index]['done']) {
            $this->addLog('step', $by, $this->items[(int) $index]['t']);
        }
        // Wer vergeben hat, erfährt, dass die Aufgabe fertig ist
        if (!$wasDone && $this->isDoneFor() && null !== $by && $by !== $this->owner) {
            $this->notify($this->owner, 'done', $by);
        } elseif ($wasDone && !$this->isDoneFor() && 'done' === ($this->newsFor($this->owner)['k'] ?? null)) {
            $this->markSeen($this->owner);
        }
    }

    /** Person verlässt den Workspace: ihre Unteraufgaben werden frei */
    public function forget(Member $m): void
    {
        foreach ($this->items as $i => $x) {
            if ($x['who'] === $m->getId()) {
                $this->items[$i]['who'] = null;
            }
        }
        unset($this->news[(string) $m->getId()]);
    }

    private function syncDone(): void
    {
        if ('routine' === $this->mode) {
            $this->doneAt = null;

            return;
        }
        $done = $this->isDoneFor();
        if ($done && null === $this->doneAt) {
            $this->doneAt = new \DateTimeImmutable();
        } elseif (!$done) {
            $this->doneAt = null;
        }
    }

    /** Beteiligt: angelegt, verantwortlich oder für eine Unteraufgabe eingetragen */
    public function involves(Member $m): bool
    {
        return $m === $this->owner || $m === $this->assignee || \in_array($m->getId(), array_column($this->items, 'who'), true);
    }

    /**
     * Tage, an denen eine Routine im Kalender steht (im Zeitraum [from, to)).
     *
     * @param list<int> $workdays 0 = Montag
     *
     * @return list<\DateTimeImmutable>
     */
    public function routineDays(\DateTimeImmutable $from, \DateTimeImmutable $to, array $workdays): array
    {
        if ('routine' !== $this->mode) {
            return [];
        }
        $workdays = $workdays ?: [0, 1, 2, 3, 4];
        $start = max($from, $this->createdAt->setTime(0, 0));
        $out = [];
        for ($d = $start; $d < $to; $d = $d->modify('+1 day')) {
            $wd = (int) $d->format('N') - 1;
            $hit = match ($this->rhythm) {
                'daily' => \in_array($wd, $workdays, true),
                'weekly' => null !== $this->rday ? $wd === $this->rday : $wd === min($workdays),
                default => null !== $this->rday
                    ? (int) $d->format('j') === min($this->rday, (int) $d->format('t'))
                    : $d->format('Y-m-d') === self::firstWorkday($d->modify('first day of this month'), $workdays)->format('Y-m-d'),
            };
            if ($hit) {
                $out[] = $d;
            }
        }

        return $out;
    }

    /** @param list<int> $workdays */
    private static function firstWorkday(\DateTimeImmutable $d, array $workdays): \DateTimeImmutable
    {
        for ($i = 0; $i < 7 && !\in_array((int) $d->format('N') - 1, $workdays, true); ++$i) {
            $d = $d->modify('+1 day');
        }

        return $d;
    }
}
