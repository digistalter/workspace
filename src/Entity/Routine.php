<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Routine: Vorlage für Aufgaben (Titel, Dauer, Unteraufgaben), je Person. */
#[ORM\Entity]
#[ORM\Table(name: 'routines')]
class Routine
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $tasks = [];

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Member::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Member $member,
        #[ORM\Column(length: 200)]
        private string $name,
        #[ORM\Column]
        private int $minutes,
    ) {
        $this->setName($name);
        $this->setMinutes($minutes);
    }

    public function getId(): ?int { return $this->id; }
    public function getMember(): Member { return $this->member; }
    public function getName(): string { return $this->name; }
    public function setName(string $n): void { $this->name = mb_substr(trim($n), 0, 200) ?: 'Routine'; }
    public function getMinutes(): int { return $this->minutes; }
    public function setMinutes(int $m): void { $this->minutes = max(15, min(24 * 60, $m)); }
    /** @return list<string> */
    public function getTasks(): array { return $this->tasks; }
    /** @param list<string> $t */
    public function setTasks(array $t): void { $this->tasks = array_slice(array_values(array_filter(array_map(static fn ($x) => mb_substr(trim((string) $x), 0, 200), $t), static fn ($x) => '' !== $x)), 0, 50); }
}
