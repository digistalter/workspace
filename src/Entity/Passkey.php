<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Passkey einer Person (WebAuthn); dient als zweiter Faktor neben dem App-Code. */
#[ORM\Entity]
#[ORM\Table(name: 'passkeys')]
#[ORM\UniqueConstraint(columns: ['credential_id'])]
class Passkey
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Member::class, inversedBy: 'passkeys')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Member $member,
        /** base64url der Kennung, die der Browser liefert */
        #[ORM\Column(length: 255)]
        private string $credentialId,
        /** Gespeicherter Schlüssel mit Zähler (JSON der Bibliothek) */
        #[ORM\Column(type: Types::TEXT)]
        private string $record,
        #[ORM\Column(length: 60)]
        private string $name,
    ) {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getMember(): Member { return $this->member; }
    public function getCredentialId(): string { return $this->credentialId; }
    public function getRecord(): string { return $this->record; }
    public function used(string $record): void { $this->record = $record; $this->lastUsedAt = new \DateTimeImmutable(); }
    public function getName(): string { return $this->name; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getLastUsedAt(): ?\DateTimeImmutable { return $this->lastUsedAt; }
}
