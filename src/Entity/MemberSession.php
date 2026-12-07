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
}
