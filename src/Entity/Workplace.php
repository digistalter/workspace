<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Arbeitsort eines Tages, nur Abweichungen von den festen Homeoffice-Tagen. */
#[ORM\Entity]
#[ORM\Table(name: 'workplace')]
#[ORM\UniqueConstraint(columns: ['member_id', 'day'])]
class Workplace
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Member $member;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $day;

    /** home | office */
    #[ORM\Column(length: 6)]
    private string $place;

    public function __construct(Member $member, \DateTimeImmutable $day, string $place)
    {
        $this->member = $member;
        $this->day = $day->setTime(0, 0);
        $this->place = 'home' === $place ? 'home' : 'office';
    }

    public function getId(): ?int { return $this->id; }
    public function getMember(): Member { return $this->member; }
    public function getDay(): \DateTimeImmutable { return $this->day; }
    public function getPlace(): string { return $this->place; }
    public function setPlace(string $p): void { $this->place = 'home' === $p ? 'home' : 'office'; }
}
