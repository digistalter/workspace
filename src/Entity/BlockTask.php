<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Was sich eine Person in einem Arbeitsblock vornimmt: eine Aufgabe, bei Aufgaben mit Schritten die gewählten Schritte.
 * Bei Serien gilt die Auswahl für einen Termin (occ); ohne occ für den Block (oder, aus älteren Daten, für die ganze Serie).
 */
#[ORM\Entity]
#[ORM\Table(name: 'block_tasks')]
#[ORM\Index(columns: ['event_id', 'occ'])]
class BlockTask
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    /** @var list<int>|null Kennungen der gewählten Schritte; null bei Aufgaben ohne Schritte */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $steps = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Event::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Event $event,
        #[ORM\ManyToOne(targetEntity: Task::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Task $task,
        #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
        private ?\DateTimeImmutable $occ = null,
    ) {}

    public function getId(): ?int { return $this->id; }
    public function getEvent(): Event { return $this->event; }
    public function setEvent(Event $e): void { $this->event = $e; }
    public function getTask(): Task { return $this->task; }
    public function getOcc(): ?\DateTimeImmutable { return $this->occ; }
    public function setOcc(?\DateTimeImmutable $d): void { $this->occ = $d; }

    /** @return list<int>|null */
    public function getSteps(): ?array { return $this->steps; }

    /** @param list<int>|null $s */
    public function setSteps(?array $s): void { $this->steps = null === $s ? null : array_values(array_unique(array_map('intval', $s))); }

    /**
     * Gewählte Schritte mit Index, in der Reihenfolge der Aufgabe; gelöschte Schritte fallen weg.
     *
     * @return list<array{i: int, id: int, t: string, who: int|null, done: bool}>
     */
    public function stepItems(): array
    {
        $out = [];
        foreach ($this->task->getItems() as $i => $x) {
            if (\in_array($x['id'], $this->steps ?? [], true)) {
                $out[] = ['i' => $i, 'id' => $x['id'], 't' => $x['t'], 'who' => $x['who'], 'done' => $x['done']];
            }
        }

        return $out;
    }
}
