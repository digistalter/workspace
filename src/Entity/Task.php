<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Eine Aufgabe: was zu tun ist, wer verantwortlich ist und bis wann, mit oder ohne Fälligkeit.
 * Zuteilungen werden angenommen oder mit Begründung abgelehnt.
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

    /** Gearbeitete Zeit in Minuten */
    #[ORM\Column(nullable: true)]
    private ?int $spent = null;

    /** Erledigt */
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
     * Eintrag im Verlauf: new (angelegt), assign (vergeben), accept, decline (mit Begründung r),
     * done, reopen, plan (eingeplant), note (Notiz angehängt). t = Notiz oder Termin.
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

    /** Zuteilung annehmen */
    public function accept(Member $by): bool
    {
        if ($by !== $this->assignee || $this->accepted) {
            return false;
        }
        $this->accepted = true;
        $this->addLog('accept', $by);
        unset($this->news[(string) $by->getId()]);
        $this->touch();

        return true;
    }

    /** Zuteilung ablehnen, mit Begründung: die Aufgabe geht an die vergebende Person zurück */
    public function decline(Member $by, string $reason): bool
    {
        if ($by !== $this->assignee || $by === $this->owner) {
            return false;
        }
        $this->assignee = $this->owner;
        $this->accepted = true;
        $this->addLog('decline', $by, '', null, $reason);
        $this->notify($this->owner, 'declined', $by);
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

    /** Darf die Person abhaken? Wer vergeben hat und wer verantwortlich ist */
    public function mayCheck(Member $m): bool { return $m === $this->owner || $m === $this->assignee; }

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

    /** Minuten aus einer Eingabe: leer = keine Angabe, sonst 0 bis 100 Stunden */
    public static function minutes(mixed $v): ?int
    {
        return null === $v || '' === $v ? null : max(0, min(6000, (int) $v));
    }

    /** Gearbeitete Zeit in Minuten */
    public function getSpent(): ?int { return $this->spent; }
    public function setSpent(mixed $m): void { $this->spent = self::minutes($m); }

    public function isDone(): bool { return $this->done; }

    /** Erledigt setzen; null = umschalten */
    public function check(?bool $value = null, ?Member $by = null): void
    {
        $this->touch();
        $was = $this->done;
        $this->done = $value ?? !$this->done;
        if ($this->done && !$was) {
            $this->doneAt = new \DateTimeImmutable();
            $this->addLog('done', $by);
            // Wer vergeben hat, erfährt, dass die Aufgabe fertig ist
            if (null !== $by && $by !== $this->owner) {
                $this->notify($this->owner, 'done', $by);
            }
        } elseif (!$this->done && $was) {
            $this->doneAt = null;
            $this->addLog('reopen', $by);
            if ('done' === ($this->newsFor($this->owner)['k'] ?? null)) {
                $this->markSeen($this->owner);
            }
        }
    }

    /** Person verlässt den Workspace: ihre Hinweise entfallen */
    public function forget(Member $m): void { unset($this->news[(string) $m->getId()]); }

    /** Beteiligt: angelegt oder verantwortlich */
    public function involves(Member $m): bool { return $m === $this->owner || $m === $this->assignee; }
}
