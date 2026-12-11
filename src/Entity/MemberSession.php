<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Angemeldetes Gerät: verknüpft eine Sitzung mit einer Person, damit sie sich einzeln oder überall abmelden lässt. */
#[ORM\Entity]
#[ORM\Table(name: 'member_sessions')]
class MemberSession
{
    #[ORM\Id, ORM\Column(length: 128)]
    private string $sessionId;

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Member $member;

    #[ORM\Column(length: 160)]
    private string $agent;

    #[ORM\Column]
    private bool $remember;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $lastSeen;

    /** Höchstens so viele Geräte je Person */
    public const MAX = 5;
    /** Ohne „Angemeldet bleiben“ endet die Sitzung nach 8 Stunden ohne Aufruf */
    public const IDLE = 28800;
    /** „Angemeldet bleiben“ gilt 30 Tage */
    public const REMEMBER = 2592000;

    /** Serie des „Angemeldet bleiben“-Tokens dieses Geräts, damit Abmelden es auch beendet */
    #[ORM\Column(length: 88, nullable: true)]
    private ?string $rememberSeries = null;

    public function __construct(string $sessionId, Member $member, string $agent, bool $remember)
    {
        $this->sessionId = $sessionId;
        $this->member = $member;
        $this->agent = mb_substr($agent, 0, 160);
        $this->remember = $remember;
        $this->createdAt = $this->lastSeen = new \DateTimeImmutable();
    }

    public function getSessionId(): string { return $this->sessionId; }
    public function getMember(): Member { return $this->member; }
    public function getAgent(): string { return $this->agent; }
    public function isRemember(): bool { return $this->remember; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getLastSeen(): \DateTimeImmutable { return $this->lastSeen; }
    public function seen(): void { $this->lastSeen = new \DateTimeImmutable(); }
    public function getRememberSeries(): ?string { return $this->rememberSeries; }
    public function setRememberSeries(string $series): void { $this->rememberSeries = $series; $this->remember = true; }

    /** Noch angemeldet? Ohne Aufruf endet eine Sitzung nach 8 Stunden, mit „Angemeldet bleiben“ nach 30 Tagen. */
    public function isAlive(?\DateTimeImmutable $now = null): bool
    {
        $age = ($now ?? new \DateTimeImmutable())->getTimestamp() - $this->lastSeen->getTimestamp();

        return $age < ($this->remember ? self::REMEMBER : self::IDLE);
    }
}
