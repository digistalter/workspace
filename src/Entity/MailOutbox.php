<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Postausgang: Mails, die beim Senden nicht durchgingen; der Cronjob versucht es weiter. Inhalt verschlüsselt. */
#[ORM\Entity]
#[ORM\Table(name: 'mail_outbox')]
class MailOutbox
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $tries = 0;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $error = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: MailAccount::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private MailAccount $account,
        #[ORM\Column(type: Types::TEXT)]
        private string $payload,
        #[ORM\ManyToOne(targetEntity: Member::class)]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?Member $sender,
    ) {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getAccount(): MailAccount { return $this->account; }
    public function getPayload(): string { return $this->payload; }
    public function getSender(): ?Member { return $this->sender; }
    public function getTries(): int { return $this->tries; }
    public function failed(string $e): void { ++$this->tries; $this->error = mb_substr($e, 0, 200); }
    public function getError(): ?string { return $this->error; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
