<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Notiz: zuerst privat; die Person, die sie angelegt hat, kann sie mit einzelnen oder allen im Workspace teilen.
 * Wer sie sieht, darf sie bearbeiten. Während jemand schreibt, ist sie für die anderen kurz gesperrt.
 */
#[ORM\Entity]
#[ORM\Table(name: 'notes')]
class Note
{
    public const MAX_BODY = 1000000;
    /** So lange gilt „schreibt gerade“ nach der letzten Änderung */
    public const EDIT_SECONDS = 20;

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 200, options: ['default' => ''])]
    private string $title = '';

    /** Bereinigtes HTML (siehe NoteContent) */
    #[ORM\Column(type: Types::TEXT)]
    private string $body = '';

    /** Für alle im Workspace sichtbar (sonst nur für die einzeln Ausgewählten) */
    #[ORM\Column(options: ['default' => false])]
    private bool $sharedAll = false;

    #[ORM\Column(options: ['default' => 1])]
    private int $version = 1;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Member $updatedBy = null;

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Member $editingBy = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $editingAt = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Member::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Member $owner,
    ) {
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
        $this->updatedBy = $owner;
    }

    public function getId(): ?int { return $this->id; }
    public function getOwner(): Member { return $this->owner; }
    public function setOwner(Member $m): void { $this->owner = $m; }
    public function getTitle(): string { return $this->title; }
    public function getBody(): string { return $this->body; }
    public function isSharedAll(): bool { return $this->sharedAll; }
    public function setSharedAll(bool $v): void { $this->sharedAll = $v; }
    public function getVersion(): int { return $this->version; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
    public function getUpdatedBy(): ?Member { return $this->updatedBy; }

    public function change(Member $by, ?string $title, ?string $body): void
    {
        if (null !== $title) {
            $this->title = mb_substr(trim($title), 0, 200);
        }
        if (null !== $body) {
            $this->body = mb_substr($body, 0, self::MAX_BODY);
        }
        ++$this->version;
        $this->updatedAt = new \DateTimeImmutable();
        $this->updatedBy = $by;
        $this->editingBy = $by;
        $this->editingAt = $this->updatedAt;
    }

    /** Jemand anderes schreibt gerade (letzte Änderung vor weniger als EDIT_SECONDS) */
    public function editingOther(Member $me): ?Member
    {
        if (null === $this->editingBy || $this->editingBy === $me || null === $this->editingAt) {
            return null;
        }

        return $this->editingAt > new \DateTimeImmutable('-'.self::EDIT_SECONDS.' seconds') ? $this->editingBy : null;
    }

    public function release(Member $me): void
    {
        if ($this->editingBy === $me) {
            $this->editingBy = null;
            $this->editingAt = null;
        }
    }
}
