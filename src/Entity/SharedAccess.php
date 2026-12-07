<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Wer ein gemeinsames Postfach sehen und bearbeiten darf. */
#[ORM\Entity]
#[ORM\Table(name: 'shared_access')]
#[ORM\UniqueConstraint(columns: ['account_id', 'member_id'])]
class SharedAccess
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: MailAccount::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private MailAccount $account,
        #[ORM\ManyToOne(targetEntity: Member::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Member $member,
    ) {}

    public function getId(): ?int { return $this->id; }
    public function getAccount(): MailAccount { return $this->account; }
    public function getMember(): Member { return $this->member; }
}
