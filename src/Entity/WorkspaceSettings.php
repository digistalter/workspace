<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/** Einstellungen des ganzen Workspace (genau eine Zeile). */
#[ORM\Entity]
#[ORM\Table(name: 'workspace')]
class WorkspaceSettings
{
    public const STATES = ['Baden-Württemberg', 'Bayern', 'Berlin', 'Brandenburg', 'Bremen', 'Hamburg', 'Hessen', 'Mecklenburg-Vorpommern', 'Niedersachsen', 'Nordrhein-Westfalen', 'Rheinland-Pfalz', 'Saarland', 'Sachsen', 'Sachsen-Anhalt', 'Schleswig-Holstein', 'Thüringen'];

    #[ORM\Id, ORM\Column]
    private int $id = 1;


    /** Leer = nur bundesweite Feiertage */
    #[ORM\Column(length: 40)]
    private string $holidayState = '';

    /** Vergangener Urlaub und Homeoffice: 2 bis 5 Jahre */
    #[ORM\Column(options: ['default' => 2])]
    private int $retentionYears = 2;

    /** Farbe des Workspace statt des Oranges (siehe Theme) */
    #[ORM\Column(length: 7, options: ['default' => '#e95420'])]
    private string $accent = '#e95420';

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastCronRun = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastBackup = null;

    public const MODE_SINGLE = 'single';
    public const MODE_TEAM = 'team';

    /** Single (nur eine Person) oder Team; aus Single wird höchstens einmal Team, nie umgekehrt */
    #[ORM\Column(length: 6, options: ['default' => 'team'])]
    private string $mode = self::MODE_TEAM;

    /** Ab diesem Tag gibt es eine Geschichte von Homeoffice und Büro (vorher nur Abweichungen) */
    #[ORM\Column(type: \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $presenceSince = null;

    /** Bis zu diesem Tag ist der Arbeitsort aller Personen festgeschrieben */
    #[ORM\Column(type: \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $presenceFixed = null;

    public function __construct()
    {
        $this->presenceSince = new \DateTimeImmutable('today');
        $this->presenceFixed = new \DateTimeImmutable('yesterday');
    }

    /** Der Workspace heißt immer so; ein eigener Name ist nicht vorgesehen */
    public function getName(): string { return 'Workspace'; }
    public function getAccent(): string { return $this->accent; }
    public function setAccent(string $hex): void { $this->accent = \App\Service\Theme::valid(strtolower($hex)) ? strtolower($hex) : \App\Service\Theme::DEFAULT; }
    public function getHolidayState(): string { return $this->holidayState; }
    public function setHolidayState(string $s): void
    {
        if ('' !== $s && !\in_array($s, self::STATES, true)) {
            throw new \InvalidArgumentException('Unbekanntes Bundesland.');
        }
        $this->holidayState = $s;
    }
    public function getRetentionYears(): int { return $this->retentionYears; }
    public function setRetentionYears(int $y): void { $this->retentionYears = max(2, min(5, $y)); }
    public function getLastCronRun(): ?\DateTimeImmutable { return $this->lastCronRun; }
    public function setLastCronRun(\DateTimeImmutable $t): void { $this->lastCronRun = $t; }
    public function isSingle(): bool { return self::MODE_SINGLE === $this->mode; }
    public function getMode(): string { return $this->mode; }
    /** Nur bei der Installation, solange noch niemand angelegt ist */
    public function chooseMode(string $mode): void { $this->mode = self::MODE_SINGLE === $mode ? self::MODE_SINGLE : self::MODE_TEAM; }
    /** Aus Single wird Team; zurück geht es nicht */
    public function becomeTeam(): void { $this->mode = self::MODE_TEAM; }
    public function maxPeople(): int { return $this->isSingle() ? 1 : Member::MAX_PEOPLE; }
    public function getPresenceSince(): \DateTimeImmutable { return $this->presenceSince ?? new \DateTimeImmutable('today'); }
    public function getPresenceFixed(): \DateTimeImmutable { return $this->presenceFixed ?? $this->getPresenceSince()->modify('-1 day'); }
    public function setPresenceFixed(\DateTimeImmutable $d): void { $this->presenceFixed = $d; }
    public function getLastBackup(): ?\DateTimeImmutable { return $this->lastBackup; }
    public function setLastBackup(\DateTimeImmutable $t): void { $this->lastBackup = $t; }
}
