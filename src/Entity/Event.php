<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Ein Eintrag im Kalender einer Person: Termin, Aufgabe oder Urlaub. */
#[ORM\Entity]
#[ORM\Table(name: 'events')]
#[ORM\Index(columns: ['starts_at'])]
#[ORM\Index(columns: ['ends_at'])]
class Event
{
    public const KINDS = ['event', 'task', 'vac'];
    public const REPEAT = ['', 'daily', 'weekly', 'biweekly', 'monthly', 'yearly'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Member $owner;

    #[ORM\Column(length: 10)]
    private string $kind = 'event';

    #[ORM\Column(length: 200)]
    private string $title = '';

    #[ORM\Column]
    private \DateTimeImmutable $startsAt;

    #[ORM\Column]
    private \DateTimeImmutable $endsAt;

    #[ORM\Column]
    private bool $allDay = false;

    /** Wiederholung: '', daily, weekly, biweekly, monthly, yearly */
    #[ORM\Column(length: 10, options: ['default' => ''])]
    private string $recurrence = '';

    /** Letzter Tag der Serie (für „Alle folgenden löschen“) */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $repeatUntil = null;

    /** @var list<string> Ausgelassene Tage einer Serie (Y-m-d) */
    #[ORM\Column(type: Types::JSON)]
    private array $exdates = [];

    #[ORM\Column(length: 200, options: ['default' => ''])]
    private string $location = '';

    #[ORM\Column(type: Types::TEXT, options: ['default' => ''])]
    private string $note = '';

    #[ORM\Column(options: ['default' => false])]
    private bool $private = false;

    /** „Als frei anzeigen“: steht im Kalender, blockiert aber nicht (z. B. Zeitfenster für einen Handwerker) */
    #[ORM\Column(name: 'show_free', options: ['default' => false])]
    private bool $free = false;

    /** Minuten vorher; null = keine */
    #[ORM\Column(nullable: true)]
    private ?int $reminder = 15;

    #[ORM\Column(options: ['default' => 0])]
    private int $travel = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $buffer = 0;

    /** @var list<array{t: string, done: bool}> Unteraufgaben */
    #[ORM\Column(type: Types::JSON)]
    private array $tasks = [];

    /** Arbeitsblock: die Aufgabe, an der in dieser Zeit gearbeitet wird */
    #[ORM\ManyToOne(targetEntity: Task::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Task $task = null;

    /** @var list<int>|null Arbeitsblock: gewählte Unteraufgaben (Index in der Aufgabe); null = alle */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $taskItems = null;

    /** Urlaub: beim Eintragen festgehaltene Zahl der Urlaubstage je Jahr, z. B. {"2026": 8, "2027": 5} */
    /** @var array<string, list<bool>> Erledigt-Stand der Unteraufgaben je Vorkommen einer Serie (Y-m-d) */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $taskState = null;

    /** @var array<int, float>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $vacationDays = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $halfStart = false;

    #[ORM\Column(options: ['default' => false])]
    private bool $halfEnd = false;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $cancelledAt = null;

    /** Kennung für Kalenderprogramme der Gäste (iCalendar UID), Version für Änderungen */
    #[ORM\Column(length: 120, options: ['default' => ''])]
    private string $icalUid = '';

    #[ORM\Column(name: 'ical_sequence', options: ['default' => 0])]
    private int $sequence = 0;

    /** Konto, von dem die Einladungen an Gäste gehen */
    #[ORM\ManyToOne(targetEntity: MailAccount::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?MailAccount $guestAccount = null;

    /** Über diesen Terminlink gebucht; bleibt im Kalender, wenn der Link gelöscht wird */
    #[ORM\ManyToOne(targetEntity: BookingLink::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?BookingLink $bookingLink = null;

    /** Über einen Terminlink gebucht: Sagt der Gast ab, fällt der Termin weg */
    #[ORM\Column(options: ['default' => false])]
    private bool $booked = false;

    /** Letzte Änderung durch die einladende Person, z. B. „neue Uhrzeit“ */
    #[ORM\Column(length: 60, nullable: true)]
    private ?string $changeNote = null;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(Member $owner, string $kind, string $title, \DateTimeImmutable $start, \DateTimeImmutable $end, bool $allDay)
    {
        $this->owner = $owner;
        $this->setKind($kind);
        $this->title = mb_substr($title, 0, 200);
        $this->setTimes($start, $end, $allDay);
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getOwner(): Member { return $this->owner; }
    public function setOwner(Member $m): void { $this->owner = $m; }
    public function getKind(): string { return $this->kind; }
    public function setKind(string $k): void { $this->kind = \in_array($k, self::KINDS, true) ? $k : 'event'; $this->free = $this->free && 'event' === $this->kind; }
    public function getTitle(): string { return $this->title; }
    public function setTitle(string $t): void { $this->title = mb_substr($t, 0, 200); }
    public function getStartsAt(): \DateTimeImmutable { return $this->startsAt; }
    public function getEndsAt(): \DateTimeImmutable { return $this->endsAt; }
    public function isAllDay(): bool { return $this->allDay; }
    public function setTimes(\DateTimeImmutable $s, \DateTimeImmutable $e, bool $allDay): void
    {
        if ($allDay) {
            $s = $s->setTime(0, 0);
            $e = $e->setTime(0, 0);
        }
        if ($e < $s) {
            $e = $s;
        }
        $this->startsAt = $s;
        $this->endsAt = $e;
        $this->allDay = $allDay;
    }
    public function getRepeat(): string { return $this->recurrence; }
    public function setRepeat(string $r): void { $this->recurrence = \in_array($r, self::REPEAT, true) ? $r : ''; }
    public function getRepeatUntil(): ?\DateTimeImmutable { return $this->repeatUntil; }
    public function setRepeatUntil(?\DateTimeImmutable $d): void { $this->repeatUntil = $d; }
    /** @return list<string> */
    public function getExdates(): array { return $this->exdates; }
    public function addExdate(string $ymd): void { if (!\in_array($ymd, $this->exdates, true)) { $this->exdates[] = $ymd; } }
    public function getLocation(): string { return $this->location; }
    public function setLocation(string $l): void { $this->location = mb_substr($l, 0, 200); }
    public function getNote(): string { return $this->note; }
    public function setNote(string $n): void { $this->note = mb_substr($n, 0, 5000); }
    public function isPrivate(): bool { return $this->private; }
    public function setPrivate(bool $p): void { $this->private = $p; }
    public function isFree(): bool { return $this->free; }
    public function setFree(bool $f): void { $this->free = $f && 'event' === $this->kind; }
    public function getReminder(): ?int { return $this->reminder; }
    public function setReminder(?int $m): void { $this->reminder = $m; }
    public function getTravel(): int { return $this->travel; }
    public function setTravel(int $m): void { $this->travel = max(0, min(480, $m)); }
    public function getBuffer(): int { return $this->buffer; }
    public function setBuffer(int $m): void { $this->buffer = max(0, min(480, $m)); }
    public function getTask(): ?Task { return $this->task; }
    public function setTask(?Task $t): void { $this->task = $t; }
    /** @return list<int>|null */
    public function getTaskItems(): ?array { return $this->taskItems; }
    /** @param list<int>|null $i */
    public function setTaskItems(?array $i): void { $this->taskItems = null === $i ? null : array_values(array_unique(array_map('intval', $i))); }

    /**
     * Unteraufgaben eines Arbeitsblocks mit Stand (für den Tag des Vorkommens) und ihrem Index in der Aufgabe.
     *
     * @return list<array{t: string, who: int|null, done: bool, i: int}>
     */
    public function blockItems(\DateTimeImmutable $day): array
    {
        if (null === $this->task) {
            return [];
        }
        $out = [];
        foreach ($this->task->itemsFor($day) as $i => $x) {
            if (null === $this->taskItems || \in_array($i, $this->taskItems, true)) {
                $out[] = $x + ['i' => $i];
            }
        }

        return $out;
    }

    /** @return list<array{t: string, done: bool}> */
    public function getTasks(): array { return $this->tasks; }
    /** @param list<array{t: string, done: bool}> $t */
    public function setTasks(array $t): void { $this->tasks = array_map(static fn ($x) => ['t' => mb_substr((string) $x['t'], 0, 200), 'done' => (bool) $x['done']], $t); }
    /** @return list<array{t: string, done: bool}> Unteraufgaben mit dem Stand eines bestimmten Vorkommens */
    public function getTasksFor(string $occ): array
    {
        if ('' === $this->recurrence) {
            return $this->tasks;
        }
        $done = ($this->taskState ?? [])[$occ] ?? [];

        return array_map(static fn (array $t, int $i) => ['t' => $t['t'], 'done' => (bool) ($done[$i] ?? false)], $this->tasks, array_keys($this->tasks));
    }

    /** @param list<bool> $done */
    public function setTaskStateFor(string $occ, array $done): void
    {
        if ('' === $this->recurrence) {
            $this->tasks = array_map(static fn (array $t, int $i) => ['t' => $t['t'], 'done' => (bool) ($done[$i] ?? false)], $this->tasks, array_keys($this->tasks));

            return;
        }
        $s = $this->taskState ?? [];
        $s[$occ] = array_map('boolval', $done);
        $this->taskState = $s;
    }

    /** @return array<int, float>|null */
    public function getVacationDays(): ?array { return $this->vacationDays; }
    /** @param array<int, float>|null $d */
    public function setVacationDays(?array $d): void { $this->vacationDays = $d; }
    public function isHalfStart(): bool { return $this->halfStart; }
    public function isHalfEnd(): bool { return $this->halfEnd; }
    public function setHalf(bool $start, bool $end): void { $this->halfStart = $start; $this->halfEnd = $end; }
    public function getCancelledAt(): ?\DateTimeImmutable { return $this->cancelledAt; }
    public function getBookingLink(): ?BookingLink { return $this->bookingLink; }
    public function setBookingLink(?BookingLink $l): void { $this->bookingLink = $l; $this->booked = $this->booked || null !== $l; }
    public function isBooked(): bool { return $this->booked; }
    public function cancel(): void { $this->cancelledAt = new \DateTimeImmutable(); }
    public function getIcalUid(): string
    {
        if ('' === $this->icalUid) {
            $this->icalUid = bin2hex(random_bytes(12)).'@workspace';
        }

        return $this->icalUid;
    }
    public function getSequence(): int { return $this->sequence; }
    public function bumpSequence(): void { ++$this->sequence; }
    public function getGuestAccount(): ?MailAccount { return $this->guestAccount; }
    public function setGuestAccount(?MailAccount $a): void { $this->guestAccount = $a; }
    public function getChangeNote(): ?string { return $this->changeNote; }
    public function setChangeNote(?string $n): void { $this->changeNote = $n; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
    public function touch(): void { $this->updatedAt = new \DateTimeImmutable(); }
}
