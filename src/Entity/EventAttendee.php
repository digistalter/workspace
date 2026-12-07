<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Eingeladene Person eines gemeinsamen Termins mit ihrer Zusage. */
#[ORM\Entity]
#[ORM\Table(name: 'event_attendees')]
#[ORM\UniqueConstraint(columns: ['event_id', 'member_id'])]
class EventAttendee
{
    public const STATUS = ['open', 'yes', 'maybe', 'no'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Event::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Event $event;

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Member $member;

    #[ORM\Column(length: 6)]
    private string $status = 'open';

    /** Hat die Person die letzte Änderung gesehen? */
    #[ORM\Column]
    private bool $seen = true;

    /** Ganz abgesagten Termin selbst weggeräumt */
    #[ORM\Column(options: ['default' => false])]
    private bool $dismissed = false;

    public function __construct(Event $event, Member $member)
    {
        $this->event = $event;
        $this->member = $member;
        $this->seen = false;
    }

    public function getId(): ?int { return $this->id; }
    public function getEvent(): Event { return $this->event; }
    public function getMember(): Member { return $this->member; }
    public function getStatus(): string { return $this->status; }
    public function setStatus(string $s): void { $this->status = \in_array($s, self::STATUS, true) ? $s : 'open'; }
    public function isSeen(): bool { return $this->seen; }
    public function setSeen(bool $s): void { $this->seen = $s; }
    public function isDismissed(): bool { return $this->dismissed; }
    public function dismiss(): void { $this->dismissed = true; }
}
