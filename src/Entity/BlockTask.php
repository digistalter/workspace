<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Was sich eine Person in einem Arbeitsblock vornimmt: eine Aufgabe; ein Block kann mehrere haben.
 * Bei Serien gilt die Auswahl für einen Termin (occ); ohne occ für den Block (oder, aus älteren Daten, für die ganze Serie).
 */
#[ORM\Entity]
#[ORM\Table(name: 'block_tasks')]
#[ORM\Index(columns: ['event_id', 'occ'])]
class BlockTask
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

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

}
