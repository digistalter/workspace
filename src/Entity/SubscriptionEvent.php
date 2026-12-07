<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Ein Vorkommen aus einem abonnierten Kalender (Serien sind beim Abruf schon aufgelöst). */
#[ORM\Entity]
#[ORM\Table(name: 'subscription_events')]
#[ORM\Index(columns: ['starts_at'])]
class SubscriptionEvent
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Subscription::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Subscription $subscription,
        #[ORM\Column(length: 200)]
        private string $title,
        #[ORM\Column(length: 300)]
        private string $location,
        #[ORM\Column]
        private \DateTimeImmutable $startsAt,
        #[ORM\Column]
        private \DateTimeImmutable $endsAt,
        #[ORM\Column]
        private bool $allDay,
    ) {
        $this->title = mb_substr($title, 0, 200);
        $this->location = mb_substr($location, 0, 300);
    }

    public function getId(): ?int { return $this->id; }
    public function getSubscription(): Subscription { return $this->subscription; }
    public function getTitle(): string { return $this->title; }
    public function getLocation(): string { return $this->location; }
    public function getStartsAt(): \DateTimeImmutable { return $this->startsAt; }
    public function getEndsAt(): \DateTimeImmutable { return $this->endsAt; }
    public function isAllDay(): bool { return $this->allDay; }
}
