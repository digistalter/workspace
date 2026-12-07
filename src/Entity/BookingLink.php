<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Terminlink: Jemand außerhalb des Workspace bucht einen freien Termin. Gilt für eine Buchung und läuft nach 7 oder 14 Tagen ab.
 */
#[ORM\Entity]
#[ORM\Table(name: 'booking_links')]
#[ORM\UniqueConstraint(columns: ['token'])]
class BookingLink
{
    public const KINDS = ['video', 'phone', 'place'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    /** Teil der Adresse; bleibt gespeichert, damit sich der Link erneut teilen lässt */
    #[ORM\Column(length: 32)]
    private string $token;

    #[ORM\Column(length: 120)]
    private string $title = '';

    #[ORM\Column(length: 10)]
    private string $kind = 'video';

    /** Videolink oder Adresse (bei „Vor Ort“), von dir beim Anlegen eingetragen */
    #[ORM\Column(length: 300)]
    private string $location = '';

    #[ORM\Column]
    private int $days = 14;

    #[ORM\Column]
    private int $duration = 30;

    #[ORM\Column]
    private int $bufferBefore = 0;

    #[ORM\Column]
    private int $bufferAfter = 0;

    /** Frühestens so viele Minuten nach dem Aufruf buchbar */
    #[ORM\Column(name: 'lead_minutes')]
    private int $lead = 1440;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $bookedAt = null;

    #[ORM\ManyToOne(targetEntity: Event::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Event $event = null;

    #[ORM\Column(length: 120)]
    private string $guestName = '';

    #[ORM\Column(length: 200)]
    private string $guestEmail = '';

    #[ORM\Column(length: 40)]
    private string $guestPhone = '';

    #[ORM\Column(type: Types::TEXT)]
    private string $message = '';

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Member::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Member $owner,
        int $days,
        ?\DateTimeImmutable $now = null,
    ) {
        $this->token = bin2hex(random_bytes(12));
        $this->createdAt = $now ?? new \DateTimeImmutable();
        $this->days = 7 === $days ? 7 : 14;
        // Bis zum Ende des letzten Tages
        $this->expiresAt = $this->createdAt->setTime(0, 0)->modify('+'.($this->days + 1).' days');
    }

    public function getId(): ?int { return $this->id; }
    public function getOwner(): Member { return $this->owner; }
    public function getToken(): string { return $this->token; }
    public function getTitle(): string { return $this->title; }
    public function setTitle(string $t): void { $this->title = mb_substr(trim($t), 0, 120); }
    public function getKind(): string { return $this->kind; }
    public function setKind(string $k): void { $this->kind = \in_array($k, self::KINDS, true) ? $k : 'video'; }
    public function isPhone(): bool { return 'phone' === $this->kind; }
    public function isPlace(): bool { return 'place' === $this->kind; }
    public function getLocation(): string { return $this->location; }
    public function setLocation(string $u): void { $this->location = mb_substr(trim($u), 0, 300); }
    public function getDays(): int { return $this->days; }
    public function getDuration(): int { return $this->duration; }
    public function setDuration(int $m): void { $this->duration = max(15, min(480, $m)); }
    public function getBufferBefore(): int { return $this->bufferBefore; }
    public function getBufferAfter(): int { return $this->bufferAfter; }
    public function setBuffers(int $before, int $after): void { $this->bufferBefore = max(0, min(120, $before)); $this->bufferAfter = max(0, min(120, $after)); }
    public function getLead(): int { return $this->lead; }
    public function setLead(int $m): void { $this->lead = max(0, min(10080, $m)); }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getExpiresAt(): \DateTimeImmutable { return $this->expiresAt; }
    public function getBookedAt(): ?\DateTimeImmutable { return $this->bookedAt; }
    public function getEvent(): ?Event { return $this->event; }
    public function getGuestName(): string { return $this->guestName; }
    public function getGuestEmail(): string { return $this->guestEmail; }
    public function getGuestPhone(): string { return $this->guestPhone; }
    public function getMessage(): string { return $this->message; }

    /** Noch buchbar: nicht gebucht und nicht abgelaufen */
    public function isOpen(?\DateTimeImmutable $now = null): bool
    {
        return null === $this->bookedAt && ($now ?? new \DateTimeImmutable()) < $this->expiresAt;
    }

    public function book(Event $e, string $name, string $email, string $phone, string $message, ?\DateTimeImmutable $now = null): void
    {
        $this->event = $e;
        $this->bookedAt = $now ?? new \DateTimeImmutable();
        $this->guestName = mb_substr(trim($name), 0, 120);
        $this->guestEmail = mb_strtolower(trim($email));
        $this->guestPhone = mb_substr(trim($phone), 0, 40);
        $this->message = mb_substr(trim($message), 0, 2000);
    }
}
