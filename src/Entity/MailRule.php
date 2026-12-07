<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Regel für neue Mails im Posteingang eines Postfachs: Bedingungen (alle müssen zutreffen), dann in einen Ordner verschieben.
 * Eigene Postfächer: Regeln der Person. Gemeinsame Postfächer: Regeln legt der Admin fest.
 */
#[ORM\Entity]
#[ORM\Table(name: 'mail_rules')]
class MailRule
{
    public const FIELDS = ['from', 'to', 'subject'];
    public const OPS = ['contains', 'is', 'ends'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    /** @var list<array{f: string, op: string, v: string}> */
    #[ORM\Column(type: Types::JSON)]
    private array $conditions = [];

    #[ORM\Column(length: 300)]
    private string $target = '';

    #[ORM\Column(options: ['default' => false])]
    private bool $markRead = false;

    #[ORM\Column(options: ['default' => true])]
    private bool $enabled = true;

    #[ORM\Column(options: ['default' => 0])]
    private int $position = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $hits = 0;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastHit = null;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: MailAccount::class)]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private MailAccount $account,
    ) {}

    public function getId(): ?int { return $this->id; }
    public function getAccount(): MailAccount { return $this->account; }
    /** @return list<array{f: string, op: string, v: string}> */
    public function getConditions(): array { return $this->conditions; }
    public function getTarget(): string { return $this->target; }
    public function setTarget(string $t): void { $this->target = $t; }
    public function isMarkRead(): bool { return $this->markRead; }
    public function setMarkRead(bool $b): void { $this->markRead = $b; }
    public function isEnabled(): bool { return $this->enabled; }
    public function setEnabled(bool $b): void { $this->enabled = $b; }
    public function getPosition(): int { return $this->position; }
    public function setPosition(int $p): void { $this->position = $p; }
    public function getHits(): int { return $this->hits; }
    public function getLastHit(): ?\DateTimeImmutable { return $this->lastHit; }

    public function hit(int $n, \DateTimeImmutable $at): void
    {
        $this->hits += $n;
        $this->lastHit = $at;
    }

    /**
     * Nur vollständige Bedingungen; Werte klein geschrieben und ohne Leerraum am Rand.
     *
     * @param array<mixed> $list
     */
    public function setConditions(array $list): void
    {
        $out = [];
        foreach ($list as $c) {
            if (!\is_array($c)) {
                continue;
            }
            $f = (string) ($c['f'] ?? '');
            $op = (string) ($c['op'] ?? '');
            $v = mb_strtolower(trim((string) ($c['v'] ?? '')));
            if (\in_array($f, self::FIELDS, true) && \in_array($op, self::OPS, true) && '' !== $v) {
                $out[] = ['f' => $f, 'op' => $op, 'v' => mb_substr($v, 0, 200)];
            }
        }
        $this->conditions = \array_slice($out, 0, 10);
    }

    /**
     * Trifft die Regel auf eine Mail zu? Erwartet die Zusammenfassung aus der Liste (fromAddr, from, to, cc, subject).
     *
     * @param array<string, mixed> $m
     */
    public function matches(array $m): bool
    {
        if ([] === $this->conditions) {
            return false;
        }
        foreach ($this->conditions as $c) {
            $values = match ($c['f']) {
                'from' => [(string) ($m['fromAddr'] ?? ''), (string) ($m['from'] ?? '')],
                'to' => array_map(static fn ($x) => (string) ($x['addr'] ?? ''), [...($m['to'] ?? []), ...($m['cc'] ?? [])]),
                default => [(string) ($m['subject'] ?? '')],
            };
            $hit = false;
            foreach ($values as $v) {
                $v = mb_strtolower(trim($v));
                if ('' !== $v && match ($c['op']) {
                    'is' => $v === $c['v'],
                    // „endet auf“: @firma.de, firma.de oder .de
                    'ends' => str_ends_with($v, $c['v']),
                    default => str_contains($v, $c['v']),
                }) {
                    $hit = true;
                    break;
                }
            }
            if (!$hit) {
                return false;
            }
        }

        return true;
    }
}
