<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Vorlage für wiederkehrende Abläufe: Titel, Beschreibung und Schritte, je Person. Daraus entsteht bei Bedarf eine Aufgabe. */
#[ORM\Entity]
#[ORM\Table(name: 'task_templates')]
class TaskTemplate
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 200)]
    private string $title;

    #[ORM\Column(type: Types::TEXT, options: ['default' => ''])]
    private string $note = '';

    /** @var list<string> Schritte */
    #[ORM\Column(type: Types::JSON)]
    private array $items = [];

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Member::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Member $member,
        string $title,
    ) {
        $this->setTitle($title);
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getMember(): Member { return $this->member; }
    public function getTitle(): string { return $this->title; }
    public function setTitle(string $t): void { $this->title = mb_substr(trim($t), 0, 200) ?: 'Neue Vorlage'; }
    public function getNote(): string { return $this->note; }
    public function setNote(string $n): void { $this->note = mb_substr($n, 0, 5000); }
    /** @return list<string> */
    public function getItems(): array { return $this->items; }
    /** @param array<mixed> $items */
    public function setItems(array $items): void
    {
        $this->items = \array_slice(array_values(array_filter(array_map(static fn ($x) => mb_substr(trim((string) (\is_array($x) ? ($x['t'] ?? '') : $x)), 0, 200), $items), static fn ($x) => '' !== $x)), 0, 50);
    }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
