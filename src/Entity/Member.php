<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\Crypto;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Scheb\TwoFactorBundle\Model\BackupCodeInterface;
use Scheb\TwoFactorBundle\Model\PreferredProviderInterface;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfiguration;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfigurationInterface;
use Scheb\TwoFactorBundle\Model\Totp\TwoFactorInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/** Eine Person im Workspace (höchstens 10). */
#[ORM\Entity]
#[ORM\Table(name: 'members')]
class Member implements UserInterface, PasswordAuthenticatedUserInterface, TwoFactorInterface, BackupCodeInterface, PreferredProviderInterface
{
    public const ROLE_ADMIN = 'admin';
    public const ROLE_USER = 'user';
    public const MAX_PEOPLE = 10;
    public const COLORS = ['#3b82c4', '#2e9d76', '#c2457a', '#7a6ff0', '#e8a33d', '#2a9db0', '#5f8f3a', '#8a6a4f', '#d0603a', '#9b59b6'];

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 80)]
    private string $name;

    #[ORM\Column(length: 40, unique: true)]
    private string $login;

    #[ORM\Column(length: 7)]
    private string $color;

    #[ORM\Column]
    private string $password = '';

    #[ORM\Column(length: 10)]
    private string $role = self::ROLE_USER;

    /** Verschlüsselter TOTP-Schlüssel; leer, solange Zwei-Faktor nicht eingerichtet ist. */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $totpSecret = null;

    /** @var Collection<int, Passkey> */
    #[ORM\OneToMany(targetEntity: Passkey::class, mappedBy: 'member')]
    private Collection $passkeys;

    /** @var list<string> Hashes der Notfallcodes */
    #[ORM\Column(type: Types::JSON)]
    private array $backupCodes = [];

    /** Urlaubstage pro Jahr, selbst festgelegt; leer = nur zählen */
    #[ORM\Column(nullable: true)]
    private ?int $vacationDays = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 1, options: ['default' => '0.0'])]
    private string $carryOver = '0.0';

    /** @var list<int> 0 = Montag … 6 = Sonntag */
    #[ORM\Column(type: Types::JSON)]
    private array $workdays = [0, 1, 2, 3, 4];

    /** @var list<int> */
    #[ORM\Column(type: Types::JSON)]
    private array $homeofficeDays = [];

    /** Arbeitszeit in Minuten ab Mitternacht (für Terminlinks) */
    #[ORM\Column(options: ['default' => 540])]
    private int $workStart = 540;

    #[ORM\Column(options: ['default' => 1020])]
    private int $workEnd = 1020;

    #[ORM\Column(options: ['default' => true])]
    private bool $showDetails = true;

    #[ORM\Column(options: ['default' => false])]
    private bool $tourSeen = false;

    /** Eigenes Bild: Version für den Abruf (var/avatars/<id>.jpg), null = Buchstabe auf Farbe */
    #[ORM\Column(length: 16, nullable: true)]
    private ?string $avatar = null;

    /** Signatur unter E-Mails, legt der Admin fest (gilt für alle Postfächer der Person) */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $signature = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastActiveAt = null;

    public function __construct(string $name, string $login, string $color, string $role = self::ROLE_USER)
    {
        $this->name = $name;
        $this->login = mb_strtolower($login);
        $this->color = $color;
        $this->role = $role;
        $this->createdAt = new \DateTimeImmutable();
        $this->passkeys = new ArrayCollection();
    }

    public function getId(): ?int { return $this->id; }
    public function getName(): string { return $this->name; }
    public function setName(string $name): void { $this->name = $name; }
    public function getFirstName(): string { return explode(' ', $this->name)[0]; }
    public function getLogin(): string { return $this->login; }
    public function getColor(): string { return $this->color; }
    public function setColor(string $color): void { $this->color = $color; }
    public function getRole(): string { return $this->role; }
    public function setRole(string $role): void { $this->role = $role; }
    public function isAdmin(): bool { return self::ROLE_ADMIN === $this->role; }
    public function getVacationDays(): ?int { return $this->vacationDays; }
    public function setVacationDays(?int $d): void { $this->vacationDays = $d; }
    public function getCarryOver(): float { return (float) $this->carryOver; }
    public function setCarryOver(float $d): void { $this->carryOver = number_format($d, 1, '.', ''); }
    /** @return list<int> */
    public function getWorkdays(): array { return $this->workdays; }
    /** @param list<int> $d */
    public function setWorkdays(array $d): void { $this->workdays = array_values(array_unique(array_map('intval', $d))); sort($this->workdays); $this->homeofficeDays = array_values(array_intersect($this->homeofficeDays, $this->workdays)); }
    /** @return list<int> */
    public function getHomeofficeDays(): array { return $this->homeofficeDays; }
    public function getWorkStart(): int { return $this->workStart; }
    public function getWorkEnd(): int { return $this->workEnd; }

    public function setWorkHours(int $start, int $end): void
    {
        $start = max(0, min(1425, $start));
        $end = max(15, min(1440, $end));
        if ($end > $start) {
            [$this->workStart, $this->workEnd] = [$start, $end];
        }
    }

    /** @param list<int> $d */
    public function setHomeofficeDays(array $d): void { $this->homeofficeDays = array_values(array_intersect(array_unique(array_map('intval', $d)), $this->workdays)); sort($this->homeofficeDays); }
    public function isShowDetails(): bool { return $this->showDetails; }
    public function setShowDetails(bool $v): void { $this->showDetails = $v; }
    public function isTourSeen(): bool { return $this->tourSeen; }
    public function getAvatar(): ?string { return $this->avatar; }
    public function setAvatar(?string $v): void { $this->avatar = $v; }
    public function getSignature(): string { return $this->signature ?? ''; }
    public function setSignature(string $s): void { $this->signature = mb_substr($s, 0, 4000); }
    public function setTourSeen(bool $v): void { $this->tourSeen = $v; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getLastActiveAt(): ?\DateTimeImmutable { return $this->lastActiveAt; }
    public function touch(): void { $this->lastActiveAt = new \DateTimeImmutable(); }

    // ---- Anmeldung ----
    public function getUserIdentifier(): string { return $this->login; }
    public function getRoles(): array { return $this->isAdmin() ? ['ROLE_USER', 'ROLE_ADMIN'] : ['ROLE_USER']; }
    public function getPassword(): string { return $this->password; }
    public function setPassword(string $hash): void { $this->password = $hash; }
    public function eraseCredentials(): void {}

    // ---- Zwei-Faktor (TOTP) ----
    public function setTotpSecret(?string $plain): void { $this->totpSecret = null === $plain ? null : Crypto::encrypt($plain); }
    /** @return list<Passkey> */
    public function getPasskeys(): array { return array_values($this->passkeys->toArray()); }
    /** Mit Passkey ist der Passkey der erste Vorschlag beim Bestätigen */
    public function getPreferredTwoFactorProvider(): ?string { return $this->passkeys->isEmpty() ? null : 'passkey'; }
    public function hasTotp(): bool { return null !== $this->totpSecret; }
    public function isTotpAuthenticationEnabled(): bool { return null !== $this->totpSecret; }
    public function getTotpAuthenticationUsername(): string { return $this->login; }
    public function getTotpAuthenticationConfiguration(): ?TotpConfigurationInterface
    {
        return null === $this->totpSecret ? null : new TotpConfiguration(Crypto::decrypt($this->totpSecret), TotpConfiguration::ALGORITHM_SHA1, 30, 6);
    }

    // ---- Notfallcodes ----
    /** @param list<string> $plainCodes */
    public function setBackupCodes(array $plainCodes): void
    {
        $this->backupCodes = array_map(static fn (string $c) => password_hash(self::normCode($c), PASSWORD_DEFAULT), $plainCodes);
    }
    public function countBackupCodes(): int { return \count($this->backupCodes); }
    public function isBackupCode(string $code): bool { return null !== $this->findBackupCode($code); }
    public function invalidateBackupCode(string $code): void
    {
        $i = $this->findBackupCode($code);
        if (null !== $i) {
            unset($this->backupCodes[$i]);
            $this->backupCodes = array_values($this->backupCodes);
        }
    }
    private function findBackupCode(string $code): ?int
    {
        foreach ($this->backupCodes as $i => $hash) {
            if (password_verify(self::normCode($code), $hash)) {
                return $i;
            }
        }

        return null;
    }
    private static function normCode(string $c): string { return strtoupper(str_replace(['-', ' '], '', $c)); }
}
