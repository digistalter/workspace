<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Abonnierter Kalender (iCalendar-Link), nur zum Ansehen, je Person. */
#[ORM\Entity]
#[ORM\Table(name: 'subscriptions')]
class Subscription
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $fetchedAt = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $error = null;

    #[ORM\Column(length: 200, options: ['default' => ''])]
    private string $etag = '';

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Member::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Member $member,
        #[ORM\Column(length: 1000)]
        private string $url,
        #[ORM\Column(length: 120)]
        private string $name,
        #[ORM\Column(length: 9)]
        private string $color,
    ) {
        $this->setName($name);
    }

    public function getId(): ?int { return $this->id; }
    public function getMember(): Member { return $this->member; }
    public function getUrl(): string { return $this->url; }
    public function getName(): string { return $this->name; }
    public function setName(string $n): void { $this->name = mb_substr(trim($n), 0, 120) ?: 'Kalender'; }
    public function getColor(): string { return $this->color; }
    public function setColor(string $c): void { $this->color = preg_match('/^#[0-9a-f]{6}$/i', $c) ? $c : $this->color; }
    public function getFetchedAt(): ?\DateTimeImmutable { return $this->fetchedAt; }
    public function getError(): ?string { return $this->error; }
    public function getEtag(): string { return $this->etag; }
    public function fetched(string $etag): void { $this->fetchedAt = new \DateTimeImmutable(); $this->error = null; $this->etag = mb_substr($etag, 0, 200); }
    public function failed(string $e): void { $this->fetchedAt = new \DateTimeImmutable(); $this->error = mb_substr($e, 0, 200); }
}
