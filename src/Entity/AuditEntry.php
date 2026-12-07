<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Protokoll: Anmeldungen und Admin-Aktionen, 90 Tage aufbewahrt. */
#[ORM\Entity]
#[ORM\Table(name: 'audit_log')]
#[ORM\Index(columns: ['created_at'])]
class AuditEntry
{
    public const KEEP_DAYS = 90;

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    private ?Member $member;

    #[ORM\Column(length: 40)]
    private string $event;

    #[ORM\Column(length: 200)]
    private string $detail;

    #[ORM\Column(length: 45)]
    private string $ip;

    #[ORM\Column(type: Types::STRING, length: 160)]
    private string $agent;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(?Member $member, string $event, string $detail, string $ip, string $agent)
    {
        $this->member = $member;
        $this->event = $event;
        $this->detail = mb_substr($detail, 0, 200);
        $this->ip = $ip;
        $this->agent = mb_substr($agent, 0, 160);
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getMember(): ?Member { return $this->member; }
    public function getEvent(): string { return $this->event; }
    public function getDetail(): string { return $this->detail; }
    public function getAgent(): string { return $this->agent; }
    public function getIp(): string { return $this->ip; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
