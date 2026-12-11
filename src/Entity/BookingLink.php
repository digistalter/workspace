<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Terminlink: Jemand außerhalb des Workspace bucht einen freien Termin.
 * Der Link gilt, bis er gelöscht wird, und lässt sich beliebig oft buchen.
 * Buchbar sind immer die nächsten 7 oder 14 Tage ab dem Aufruf.
 */
#[ORM\Entity]
#[ORM\Table(name: 'booking_links')]
#[ORM\UniqueConstraint(columns: ['token'])]
class BookingLink
{
    public const KINDS = ['video', 'phone', 'place'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    /** Zufällig, 24 Hex-Zeichen */
    #[ORM\Column(length: 32)]
    private string $token;

    #[ORM\Column(length: 120)]
    private string $title = '';

    /** Angebotene Arten, durch Komma getrennt (video, phone, place); der Gast wählt eine davon */
    #[ORM\Column(length: 20, options: ['default' => 'video'])]
    private string $kinds = 'video';

    #[ORM\Column(length: 300, options: ['default' => ''])]
    private string $videoUrl = '';

    #[ORM\Column(length: 300, options: ['default' => ''])]
    private string $address = '';

    #[ORM\Column]
    private int $days = 14;

    #[ORM\Column]
    private int $duration = 30;

    #[ORM\Column]
    private int $bufferBefore = 0;

    #[ORM\Column]
    private int $bufferAfter = 0;

    /** Vorlauf in Minuten: so früh frühestens */
    #[ORM\Column(name: 'lead_minutes')]
    private int $lead = 1440;

    /** Höchstens so viele Buchungen über diesen Link an einem Tag (0 = ohne Grenze) */
    #[ORM\Column(options: ['default' => 0])]
    private int $maxPerDay = 0;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Member::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Member $owner,
        int $days,
        ?\DateTimeImmutable $now = null,
    ) {
        $this->token = bin2hex(random_bytes(12));
        $this->createdAt = $now ?? new \DateTimeImmutable();
        $this->setDays($days);
    }

    public function getId(): ?int { return $this->id; }
    public function getOwner(): Member { return $this->owner; }
    public function getToken(): string { return $this->token; }
    public function getTitle(): string { return $this->title; }
    public function setTitle(string $t): void { $this->title = mb_substr(trim($t), 0, 120); }
    /** @return list<string> */
    public function getKinds(): array { return array_values(array_intersect(self::KINDS, explode(',', $this->kinds))); }
    /** @param list<string> $k */
    public function setKinds(array $k): void
    {
        $k = array_values(array_intersect(self::KINDS, $k));
        $this->kinds = implode(',', [] !== $k ? $k : ['video']);
    }
    public function offers(string $kind): bool { return \in_array($kind, $this->getKinds(), true); }
    public function getVideoUrl(): string { return $this->videoUrl; }
    public function setVideoUrl(string $u): void { $this->videoUrl = mb_substr(trim($u), 0, 300); }
    public function getAddress(): string { return $this->address; }
    public function setAddress(string $a): void { $this->address = mb_substr(trim($a), 0, 300); }
    public function getDays(): int { return $this->days; }
    public function setDays(int $d): void { $this->days = 7 === $d ? 7 : 14; }
    public function getDuration(): int { return $this->duration; }
    public function setDuration(int $m): void { $this->duration = max(15, min(480, $m)); }
    public function getBufferBefore(): int { return $this->bufferBefore; }
    public function getBufferAfter(): int { return $this->bufferAfter; }
    public function setBuffers(int $before, int $after): void { $this->bufferBefore = max(0, min(120, $before)); $this->bufferAfter = max(0, min(120, $after)); }
    public function getLead(): int { return $this->lead; }
    public function setLead(int $m): void { $this->lead = max(0, min(10080, $m)); }
    public function getMaxPerDay(): int { return $this->maxPerDay; }
    public function setMaxPerDay(int $n): void { $this->maxPerDay = max(0, min(20, $n)); }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    /** Ende des buchbaren Zeitraums, gerechnet ab heute: heute und die nächsten 7 oder 14 Tage */
    public function until(?\DateTimeImmutable $now = null): \DateTimeImmutable
    {
        return ($now ?? new \DateTimeImmutable())->setTime(0, 0)->modify('+'.($this->days + 1).' days');
    }
}
