<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Einladungslink: gilt 7 Tage und lässt sich nur einmal nutzen. Gespeichert wird nur der Hash des Tokens. */
#[ORM\Entity]
#[ORM\Table(name: 'invitations')]
class Invitation
{
    public const VALID_DAYS = 7;

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 80)]
    private string $name;

    #[ORM\Column(length: 7)]
    private string $color;

    #[ORM\Column(length: 10)]
    private string $role;

    #[ORM\Column(length: 64, unique: true)]
    private string $tokenHash;

    #[ORM\Column]
    private \DateTimeImmutable $expiresAt;

    /** Wird gesetzt, wenn ein bestehender Zugang zurückgesetzt wird (gleicher Ablauf wie eine Einladung). */
    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private ?Member $resetFor = null;

    /** Vorab vom Admin festgelegt, geht beim Annehmen auf die Person über */
    #[ORM\Column(type: \Doctrine\DBAL\Types\Types::TEXT, nullable: true)]
    private ?string $signature = null;

    /** @var list<int> Gemeinsame Postfächer, auf die die Person Zugriff bekommt */
    #[ORM\Column(type: \Doctrine\DBAL\Types\Types::JSON, nullable: true)]
    private ?array $sharedBoxes = null;

    public function __construct(string $name, string $color, string $role, string $token, ?Member $resetFor = null)
    {
        $this->name = $name;
        $this->color = $color;
        $this->role = $role;
        $this->tokenHash = self::hash($token);
        $this->expiresAt = new \DateTimeImmutable('+'.self::VALID_DAYS.' days');
        $this->resetFor = $resetFor;
    }

    public static function hash(string $token): string { return hash('sha256', $token); }

    public function getId(): ?int { return $this->id; }
    public function getName(): string { return $this->name; }
    public function getColor(): string { return $this->color; }
    public function getRole(): string { return $this->role; }
    public function getExpiresAt(): \DateTimeImmutable { return $this->expiresAt; }
    public function isExpired(): bool { return $this->expiresAt < new \DateTimeImmutable(); }
    public function getResetFor(): ?Member { return $this->resetFor; }
    public function getSignature(): string { return $this->signature ?? ''; }
    public function setSignature(string $s): void { $this->signature = mb_substr($s, 0, 4000); }
    /** @return list<int> */
    public function getSharedBoxes(): array { return array_map('intval', $this->sharedBoxes ?? []); }
    /** @param list<int> $ids */
    public function setSharedBoxes(array $ids): void { $this->sharedBoxes = array_values(array_unique(array_map('intval', $ids))); }
}
