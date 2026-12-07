<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Gemeinsames Postfach: Stand einer Unterhaltung (offen, in Arbeit, beantwortet, erledigt),
 * wer gerade antwortet (Sperre mit Lebenszeichen) und ob ein Entwurf liegt.
 */
#[ORM\Entity]
#[ORM\Table(name: 'mail_threads')]
#[ORM\UniqueConstraint(columns: ['account_id', 'thread_key'])]
class MailThreadState
{
    public const LIVE_SECONDS = 90;

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 10)]
    private string $status = 'open';

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Member $person = null;

    /** Sperre: wer schreibt gerade die Antwort */
    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Member $lockedBy = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $heartbeat = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $draftSince = null;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /** Wessen angefangene Antwort zuletzt übernommen wurde (für den Hinweis an diese Person) */
    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Member $takenFrom = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: MailAccount::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private MailAccount $account,
        #[ORM\Column(length: 200)]
        private string $threadKey,
    ) {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getThreadKey(): string { return $this->threadKey; }
    public function getStatus(): string { return $this->status; }
    public function getPerson(): ?Member { return $this->person; }
    public function setStatus(string $s, ?Member $by): void { $this->status = \in_array($s, ['open', 'work', 'answered', 'done'], true) ? $s : 'open'; $this->person = $by; $this->updatedAt = new \DateTimeImmutable(); }
    public function getLockedBy(): ?Member { return $this->lockedBy; }
    /** Jemand schreibt gerade (Lebenszeichen jünger als 90 Sekunden) */
    public function isLive(): bool { return null !== $this->lockedBy && null !== $this->heartbeat && $this->heartbeat > new \DateTimeImmutable('-'.self::LIVE_SECONDS.' seconds'); }
    public function getDraftSince(): ?\DateTimeImmutable { return $this->draftSince; }
    public function lock(Member $m): void
    {
        if (null !== $this->lockedBy && $this->lockedBy !== $m) {
            $this->takenFrom = $this->lockedBy;
            $this->draftSince = null;
        }
        $this->lockedBy = $m;
        $this->heartbeat = new \DateTimeImmutable();
        $this->draftSince ??= new \DateTimeImmutable();
    }
    public function getTakenFrom(): ?Member { return $this->takenFrom; }
    public function beat(): void { $this->heartbeat = new \DateTimeImmutable(); }
    public function unlock(): void { $this->lockedBy = null; $this->heartbeat = null; $this->draftSince = null; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
}
