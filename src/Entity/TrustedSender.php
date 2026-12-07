<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** „Bei diesem Absender immer“: externe Bilder werden geladen. */
#[ORM\Entity]
#[ORM\Table(name: 'trusted_senders')]
#[ORM\UniqueConstraint(columns: ['member_id', 'address'])]
class TrustedSender
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Member::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Member $member,
        #[ORM\Column(length: 200)]
        private string $address,
    ) {}

    public function getId(): ?int { return $this->id; }
    public function getAddress(): string { return $this->address; }
}
