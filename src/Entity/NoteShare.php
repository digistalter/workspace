<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Mit wem eine Notiz einzeln geteilt ist. */
#[ORM\Entity]
#[ORM\Table(name: 'note_shares')]
#[ORM\UniqueConstraint(columns: ['note_id', 'member_id'])]
class NoteShare
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Note::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Note $note,
        #[ORM\ManyToOne(targetEntity: Member::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Member $member,
    ) {}

    public function getId(): ?int { return $this->id; }
    public function getNote(): Note { return $this->note; }
    public function getMember(): Member { return $this->member; }
}
