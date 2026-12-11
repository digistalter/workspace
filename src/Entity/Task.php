<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Eine Aufgabe: was zu tun ist, wer verantwortlich ist und bis wann, mit oder ohne Fälligkeit.
 * Zuteilungen (Aufgabe oder Schritt) werden angenommen oder mit Begründung abgelehnt.
 * Wann daran gearbeitet wird, plant jede Person selbst in Arbeitsblöcken (BlockTask).
 */
#[ORM\Entity]
#[ORM\Table(name: 'tasks')]
class Task
{
    public const MODES = ['due', 'open'];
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

    /** Hat die verantwortliche Person die Aufgabe angenommen? */
    #[ORM\Column(options: ['default' => true])]
    private bool $accepted = true;

    #[ORM\Column(length: 200)]
    private string $title;

    #[ORM\Column(type: Types::TEXT, options: ['default' => ''])]
    private string $note = '';

    #[ORM\Column(length: 10)]
    private string $mode = 'open';

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $due = null;

    /**
     * Unteraufgaben (Schritte) mit fester Kennung, eigener Person (null = wer für die Aufgabe zuständig ist),
     * angenommen (ok), Häkchen und Aufwand in Minuten.
     *
     * @var list<array{id: int, t: string, who: int|null, ok: bool, done: bool, min: int|null}>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $items = [];

    /** Gearbeitete Zeit in Minuten, solange es keine Unteraufgaben gibt */
    #[ORM\Column(nullable: true)]
    private ?int $spent = null;

    /** Erledigt (nur ohne Unteraufgaben; mit Unteraufgaben zählen deren Häkchen) */
    #[ORM\Column(options: ['default' => false])]
    private bool $done = false;

    /**
     * Ungelesene Hinweise je Person (Mitglieds-ID): „new“ = neu zugeteilt, „done“ = von jemand anderem erledigt,
     * „back“ = zurück, weil die verantwortliche Person den Workspace verlassen hat, „declined“ = abgelehnt.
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

    /** @var list<array{k: string, by: int|null, at: string, t?: string, to?: int, r?: string}>|null Verlauf, neueste zuerst */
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
        $this->accepted = $assignee === $owner;
        $this->notify($assignee, 'new', $owner);
        $this->addLog('new', $owner, '', $assignee);
    }

    /**
     * Eintrag im Verlauf: new (angelegt), assign (vergeben), accept, decline (mit Begründung r), step (Schritt erledigt),
     * done, reopen, plan (eingeplant), note (Notiz angehängt). t = Schritt oder Notiz.
     */
    public function addLog(string $kind, ?Member $by, string $text = '', ?Member $to = null, string $reason = ''): void
    {
        $e = ['k' => $kind, 'by' => $by?->getId(), 'at' => (new \DateTimeImmutable())->format(DATE_ATOM)];
        if ('' !== $text) {
            $e['t'] = mb_substr($text, 0, 200);
        }
        if ('' !== $reason) {
            $e['r'] = mb_substr($reason, 0, 500);
        }
        if (null !== $to) {
            $e['to'] = $to->getId();
        }
        $this->log = \array_slice([$e, ...($this->log ?? [])], 0, self::LOG_MAX);
    }

    /** @return list<array{k: string, by: int|null, at: string, t?: string, to?: int, r?: string}> */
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
    /** Neu zuteilen; wer sich selbst nimmt oder ohne handelnde Person (System) muss nicht annehmen */
    public function setAssignee(Member $m, ?Member $by = null): void
    {
        if ($m !== $this->assignee) {
            unset($this->news[(string) $this->assignee->getId()]);
            $this->assignee = $m;
            $this->accepted = null === $by || $m === $by;
            $this->notify($m, 'new', $by ?? $this->owner);
            $this->addLog('assign', $by ?? $this->owner, '', $m);
        }
    }

    public function isAccepted(): bool { return $this->accepted; }

    /** Index eines Schritts nach Kennung */
    public function stepIndex(int $id): ?int
    {
        foreach ($this->items as $i => $x) {
            if ($x['id'] === $id) {
                return $i;
            }
        }

        return null;
    }

    /** Zuteilung annehmen: die Aufgabe (step null) oder einen eigenen Schritt */
    public function accept(Member $by, ?int $step = null): bool
    {
        if (null === $step) {
            if ($by !== $this->assignee || $this->accepted) {
                return false;
            }
            $this->accepted = true;
            $this->addLog('accept', $by);
        } else {
            $i = $this->stepIndex($step);
            if (null === $i || $this->items[$i]['who'] !== $by->getId() || $this->items[$i]['ok']) {
                return false;
            }
            $this->items[$i]['ok'] = true;
            $this->addLog('accept', $by, $this->items[$i]['t']);
        }
        unset($this->news[(string) $by->getId()]);
        $this->touch();

        return true;
    }

    /**
     * Zuteilung ablehnen, mit Begründung: die Aufgabe geht an die vergebende Person zurück,
     * ein Schritt an die Person, die für die Aufgabe zuständig ist.
     */
    public function decline(Member $by, string $reason, ?int $step = null): bool
    {
        if (null === $step) {
            if ($by !== $this->assignee || $by === $this->owner) {
                return false;
            }
            $this->assignee = $this->owner;
            $this->accepted = true;
            $this->addLog('decline', $by, '', null, $reason);
            $this->notify($this->owner, 'declined', $by);
        } else {
            $i = $this->stepIndex($step);
            if (null === $i || $this->items[$i]['who'] !== $by->getId()) {
                return false;
            }
            $this->items[$i]['who'] = null;
            $this->items[$i]['ok'] = true;
            $this->addLog('decline', $by, $this->items[$i]['t'], null, $reason);
            $this->notify($this->assignee, 'declined', $by);
            if ($this->owner !== $this->assignee) {
                $this->notify($this->owner, 'declined', $by);
            }
        }
        unset($this->news[(string) $by->getId()]);
        $this->touch();

        return true;
    }

    /** Vergebende Person (wenn jemand den Workspace verlässt) */
    public function setOwner(Member $m): void { $this->owner = $m; }
    public function getTitle(): string { return $this->title; }
    public function setTitle(string $t): void { $this->title = mb_substr(trim($t), 0, 200) ?: 'Neue Aufgabe'; }
    public function getNote(): string { return $this->note; }
    public function setNote(string $n): void { $this->note = $n; }
    public function getMode(): string { return $this->mode; }
    public function getDue(): ?\DateTimeImmutable { return $this->due; }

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

    /** Mit Fälligkeit oder ohne Datum */
    public function setSchedule(string $mode, ?\DateTimeImmutable $due): void
    {
        $this->mode = 'due' === $mode && null !== $due ? 'due' : 'open';
        $this->due = 'due' === $this->mode ? $due : null;
    }

    /** @return list<array{id: int, t: string, who: int|null, ok: bool, done: bool, min: int|null}> */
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
     * Unteraufgaben setzen. Schritte mit Kennung (id) behalten Häkchen und Aufwand, neue bekommen eine Kennung.
     * Häkchen kommen aus dem bisherigen Stand, damit gleichzeitiges Abhaken durch andere nicht verloren geht;
     * nur mit $withState aus den übergebenen Daten. Wer einen Schritt jemand anderem gibt, wartet auf die Annahme.
     *
     * @param list<array{id?: mixed, t?: mixed, who?: mixed, done?: mixed, min?: mixed}> $items
     */
    public function setItems(array $items, bool $withState = false, ?Member $by = null): void
    {
        $old = [];
        $byText = [];
        foreach ($this->items as $o) {
            $old[$o['id']] = $o;
            $byText[$o['t']][] = $o['id'];
        }
        $next = max([0, ...array_keys($old)]) + 1;
        $out = [];
        $used = [];
        foreach ($items as $x) {
            $t = mb_substr(trim((string) ($x['t'] ?? '')), 0, 200);
            if ('' === $t) {
                continue;
            }
            $id = isset($x['id']) && isset($old[(int) $x['id']]) && !isset($used[(int) $x['id']]) ? (int) $x['id'] : null;
            // Ohne Kennung: derselbe Text wie vorher (älterer Stand der Oberfläche)
            while (null === $id && [] !== ($byText[$t] ?? [])) {
                $c = array_shift($byText[$t]);
                $id = isset($used[$c]) ? null : $c;
            }
            $o = null !== $id ? $old[$id] : null;
            $id ??= $next++;
            $used[$id] = true;
            $who = isset($x['who']) ? (int) $x['who'] : null;
            $ok = null === $who || ($o['who'] ?? false) === $who ? ($o['ok'] ?? true) || null === $who : null === $by || $who === $by->getId();
            $out[] = [
                'id' => $id, 't' => $t, 'who' => $who, 'ok' => (bool) $ok,
                'done' => $withState ? (bool) ($x['done'] ?? false) : (bool) ($o['done'] ?? false),
                'min' => \array_key_exists('min', $x) ? self::minutes($x['min']) : ($o['min'] ?? null),
            ];
            if (null !== $who && $who !== ($o['who'] ?? null) && !$ok && null !== $by) {
                $this->news[(string) $who] = ['k' => 'new', 'by' => $by->getId()];
            }
        }
        // Erste Unteraufgabe übernimmt den Aufwand, der bisher an der Aufgabe stand
        if ([] === $this->items && [] !== $out && null !== $this->spent) {
            $out[0]['min'] ??= $this->spent;
            $this->spent = null;
        }
        $this->items = $out;
        $this->syncDone();
    }

    public function isDone(): bool
    {
        return [] === $this->items ? $this->done : !\in_array(false, array_column($this->items, 'done'), true);
    }

    /**
     * Häkchen setzen: ein Schritt (Index) oder alles ('all'); null = umschalten.
     */
    public function check(int|string $index, ?bool $value = null, ?Member $by = null): void
    {
        $this->touch();
        $wasDone = $this->isDone();
        $stepWas = 'all' !== $index && isset($this->items[(int) $index]) ? $this->items[(int) $index]['done'] : null;
        if ([] === $this->items) {
            $this->done = $value ?? !$this->done;
        } elseif ('all' === $index) {
            $to = $value ?? !$this->isDone();
            foreach ($this->items as $i => $x) {
                $this->items[$i]['done'] = $to;
            }
        } elseif (isset($this->items[(int) $index])) {
            $this->items[(int) $index]['done'] = $value ?? !$this->items[(int) $index]['done'];
        }
        $this->syncDone();
        if (!$wasDone && $this->isDone()) {
            $this->addLog('done', $by);
        } elseif ($wasDone && !$this->isDone()) {
            $this->addLog('reopen', $by);
        } elseif (false === $stepWas && $this->items[(int) $index]['done']) {
            $this->addLog('step', $by, $this->items[(int) $index]['t']);
        }
        // Wer vergeben hat, erfährt, dass die Aufgabe fertig ist
        if (!$wasDone && $this->isDone() && null !== $by && $by !== $this->owner) {
            $this->notify($this->owner, 'done', $by);
        } elseif ($wasDone && !$this->isDone() && 'done' === ($this->newsFor($this->owner)['k'] ?? null)) {
            $this->markSeen($this->owner);
        }
    }

    /** Person verlässt den Workspace: ihre Unteraufgaben werden frei */
    public function forget(Member $m): void
    {
        foreach ($this->items as $i => $x) {
            if ($x['who'] === $m->getId()) {
                $this->items[$i]['who'] = null;
                $this->items[$i]['ok'] = true;
            }
        }
        unset($this->news[(string) $m->getId()]);
    }

    private function syncDone(): void
    {
        $done = $this->isDone();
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
}
