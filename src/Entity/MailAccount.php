<?php

declare(strict_types=1);

namespace App\Entity;

use App\Security\Crypto;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Ein vorhandenes Postfach beim Anbieter (IMAP/SMTP). Streng getrennt:
 * eigene Konten gehören einer Person, gemeinsame Postfächer haben keinen Besitzer, nur eine Zugriffsliste.
 */
#[ORM\Entity]
#[ORM\Table(name: 'mail_accounts')]
class MailAccount
{
    public const PROTECTED = 'protected';
    public const SHARED = 'shared';

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Member $owner;

    /** Vorbereitet für eine eingeladene Person; beim Annehmen geht das Postfach auf sie über */
    #[ORM\ManyToOne(targetEntity: Invitation::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Invitation $invitation = null;

    #[ORM\Column(length: 10)]
    private string $kind;

    #[ORM\Column(length: 60)]
    private string $name;

    #[ORM\Column(length: 200)]
    private string $address;

    /** Absendername, z. B. „Anna Kern“ oder „Kern Design“ */
    #[ORM\Column(length: 100)]
    private string $displayName;

    #[ORM\Column(length: 200)]
    private string $imapHost = '';

    #[ORM\Column]
    private int $imapPort = 993;

    /** ssl | starttls | none */
    #[ORM\Column(length: 10)]
    private string $imapSecurity = 'ssl';

    #[ORM\Column(length: 200)]
    private string $smtpHost = '';

    #[ORM\Column]
    private int $smtpPort = 465;

    #[ORM\Column(length: 10)]
    private string $smtpSecurity = 'ssl';

    #[ORM\Column(length: 200)]
    private string $login = '';

    /** Passwort verschlüsselt (Schlüssel außerhalb der Datenbank) */
    #[ORM\Column(type: Types::TEXT)]
    private string $secret = '';

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Member $setupBy = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $error = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $failCount = 0;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $nextCheck = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $unread = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $position = 0;

    /** Bild eines gemeinsamen Postfachs: Version für den Abruf (var/avatars/box-<id>.jpg), null = Buchstabe */
    #[ORM\Column(length: 16, nullable: true)]
    private ?string $avatar = null;

    /** Regeln: höchste UID im Posteingang, die schon geprüft wurde (null = ab jetzt) */
    #[ORM\Column(nullable: true)]
    private ?int $rulesUid = null;

    public function __construct(?Member $owner, string $kind, string $name, string $address, string $displayName)
    {
        $this->owner = $owner;
        $this->kind = self::SHARED === $kind ? self::SHARED : self::PROTECTED;
        $this->name = mb_substr($name, 0, 60);
        $this->address = mb_strtolower(trim($address));
        $this->displayName = mb_substr($displayName, 0, 100);
    }

    public function getId(): ?int { return $this->id; }
    public function getOwner(): ?Member { return $this->owner; }
    public function getInvitation(): ?Invitation { return $this->invitation; }
    public function setInvitation(?Invitation $i): void { $this->invitation = $i; }
    /** Vorbereitetes Postfach der Person übergeben, die die Einladung angenommen hat */
    public function assignTo(Member $m): void { $this->owner = $m; $this->invitation = null; }
    public function setOwner(?Member $m): void { $this->owner = $m; }
    public function getKind(): string { return $this->kind; }
    public function setKind(string $k): void { $this->kind = $k; }
    public function isShared(): bool { return self::SHARED === $this->kind; }
    public function isProtected(): bool { return self::PROTECTED === $this->kind; }
    public function getName(): string { return $this->name; }
    public function setName(string $n): void { $this->name = mb_substr($n, 0, 60); }
    public function getAddress(): string { return $this->address; }
    public function getDisplayName(): string { return $this->displayName; }
    public function setDisplayName(string $n): void { $this->displayName = mb_substr($n, 0, 100); }
    public function getImapHost(): string { return $this->imapHost; }
    public function getImapPort(): int { return $this->imapPort; }
    public function getImapSecurity(): string { return $this->imapSecurity; }
    public function getSmtpHost(): string { return $this->smtpHost; }
    public function getSmtpPort(): int { return $this->smtpPort; }
    public function getSmtpSecurity(): string { return $this->smtpSecurity; }
    public function getLogin(): string { return $this->login; }
    public function setServer(string $imapHost, int $imapPort, string $imapSec, string $smtpHost, int $smtpPort, string $smtpSec, string $login): void
    {
        $this->imapHost = trim($imapHost);
        $this->imapPort = $imapPort;
        $this->imapSecurity = \in_array($imapSec, ['ssl', 'starttls', 'none'], true) ? $imapSec : 'ssl';
        $this->smtpHost = trim($smtpHost);
        $this->smtpPort = $smtpPort;
        $this->smtpSecurity = \in_array($smtpSec, ['ssl', 'starttls', 'none'], true) ? $smtpSec : 'ssl';
        $this->login = trim($login);
    }
    public function setPassword(string $plain): void { $this->secret = Crypto::encrypt($plain); }
    public function getPassword(): string { return '' === $this->secret ? '' : Crypto::decrypt($this->secret); }
    public function getSetupBy(): ?Member { return $this->setupBy; }
    public function setSetupBy(?Member $m): void { $this->setupBy = $m; }
    public function getError(): ?string { return $this->error; }
    /** Bei Fehlern seltener versuchen, damit der Anbieter nicht weiter sperrt */
    public function fail(string $error): void
    {
        $this->error = mb_substr($error, 0, 200);
        ++$this->failCount;
        $this->nextCheck = new \DateTimeImmutable('+'.min(60, 2 ** min($this->failCount, 6)).' minutes');
    }
    public function ok(): void { $this->error = null; $this->failCount = 0; $this->nextCheck = null; }
    public function getNextCheck(): ?\DateTimeImmutable { return $this->nextCheck; }
    public function getUnread(): int { return $this->unread; }
    public function setUnread(int $n): void { $this->unread = $n; }
    public function getPosition(): int { return $this->position; }
    public function setPosition(int $p): void { $this->position = $p; }
    public function getAvatar(): ?string { return $this->avatar; }
    public function getRulesUid(): ?int { return $this->rulesUid; }
    public function setRulesUid(?int $u): void { $this->rulesUid = $u; }
    public function setAvatar(?string $v): void { $this->avatar = $v; }
    public function isDemo(): bool { return 'demo' === $this->imapHost; }
}
