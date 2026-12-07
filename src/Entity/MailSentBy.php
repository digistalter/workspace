<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Gemeinsames Postfach: Wer hat diese Mail geschrieben? */
#[ORM\Entity]
#[ORM\Table(name: 'mail_sent_by')]
#[ORM\Index(columns: ['message_id'])]
class MailSentBy
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private \DateTimeImmutable $sentAt;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: MailAccount::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private MailAccount $account,
        #[ORM\Column(length: 250)]
        private string $messageId,
        #[ORM\ManyToOne(targetEntity: Member::class)]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?Member $member,
    ) {
        $this->sentAt = new \DateTimeImmutable();
    }

    public function getMessageId(): string { return $this->messageId; }
    public function getMember(): ?Member { return $this->member; }
    public function getSentAt(): \DateTimeImmutable { return $this->sentAt; }
}
