<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Kontakt: privat (owner gesetzt) oder gemeinsam (owner leer). Eindeutig über die E-Mail-Adresse.
 * Gelöschte bleiben als Merker stehen, damit gesammelte Kontakte nicht wiederkommen.
 */
#[ORM\Entity]
#[ORM\Table(name: 'contacts')]
#[ORM\Index(columns: ['address'])]
class Contact
{
    /** „name“ ist der Anzeigename: Vor- und Nachname, sonst Firma, sonst die Adresse */
    public const FIELDS = ['firstName', 'lastName', 'company', 'phone', 'birthday', 'note'];
    private const COMPANY = '/\b(GmbH|gGmbH|mbH|AG|UG|KG|OHG|GbR|PartG|e\.\s?K\.|e\.\s?V\.|SE|Ltd\.?|Inc\.?|LLC|S\.?A\.?|B\.?V\.?|Co\.?)\s*(&\s*Co\.?\s*(KG)?)?$/u';

    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 120)]
    private string $name;

    #[ORM\Column(length: 80, options: ['default' => ''])]
    private string $firstName = '';

    #[ORM\Column(length: 80, options: ['default' => ''])]
    private string $lastName = '';

    #[ORM\Column(length: 120, options: ['default' => ''])]
    private string $company = '';

    #[ORM\Column(length: 40, options: ['default' => ''])]
    private string $phone = '';

    /** „14.03.“ oder „14.03.1990“ */
    #[ORM\Column(length: 11, options: ['default' => ''])]
    private string $birthday = '';

    #[ORM\Column(type: Types::TEXT)]
    private string $note = '';

    #[ORM\Column(options: ['default' => false])]
    private bool $auto = false;

    #[ORM\Column(options: ['default' => false])]
    private bool $deleted = false;

    /** Aus welchem gemeinsamen Postfach gesammelt */
    #[ORM\Column(length: 60, options: ['default' => ''])]
    private string $source = '';

    #[ORM\ManyToOne(targetEntity: Member::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Member $updatedBy = null;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /** @var list<int> Personen, die den Geburtstag dieses gemeinsamen Kontakts im Kalender sehen wollen */
    #[ORM\Column(type: Types::JSON)]
    private array $bdayShow = [];

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Member::class)]
        #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
        private ?Member $owner,
        #[ORM\Column(length: 200)]
        private string $address,
        string $name,
    ) {
        $this->address = mb_strtolower(trim($address));
        $this->name = mb_substr(trim($name), 0, 120) ?: $this->address;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getOwner(): ?Member { return $this->owner; }
    public function setOwner(?Member $m): void { $this->owner = $m; }
    public function isShared(): bool { return null === $this->owner; }
    public function getAddress(): string { return $this->address; }
    public function getName(): string { return $this->name; }
    public function getPhone(): string { return $this->phone; }
    public function getBirthday(): string { return $this->birthday; }
    public function getNote(): string { return $this->note; }
    public function isAuto(): bool { return $this->auto; }
    public function setAuto(bool $a): void { $this->auto = $a; }
    public function isDeleted(): bool { return $this->deleted; }
    public function setDeleted(bool $d): void { $this->deleted = $d; }
    public function getSource(): string { return $this->source; }
    public function setSource(string $s): void { $this->source = mb_substr($s, 0, 60); }
    public function getUpdatedBy(): ?Member { return $this->updatedBy; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }

    public function getCompany(): string { return $this->parts()[2]; }

    /**
     * Vorname, Nachname, Firma. Ältere Kontakte haben nur einen Namen: der wird sinnvoll aufgeteilt
     * (Firmenendung wie GmbH → Firma, sonst letztes Wort → Nachname) und erst beim Bearbeiten gespeichert.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public function parts(): array
    {
        if ('' !== $this->firstName || '' !== $this->lastName || '' !== $this->company || $this->name === $this->address || '' === trim($this->name)) {
            return [$this->firstName, $this->lastName, $this->company];
        }
        $n = trim($this->name);
        if (preg_match(self::COMPANY, $n) || str_contains($n, '@')) {
            return ['', '', $n];
        }
        $pos = mb_strrpos($n, ' ');

        return false === $pos ? [$n, '', ''] : [mb_substr($n, 0, $pos), mb_substr($n, $pos + 1), ''];
    }

    public function get(string $field): string
    {
        [$first, $last, $company] = $this->parts();

        return match ($field) { 'name' => $this->name, 'firstName' => $first, 'lastName' => $last, 'company' => $company, 'phone' => $this->phone, 'birthday' => $this->birthday, 'note' => $this->note, default => '' };
    }

    public function set(string $field, string $v, ?Member $by): void
    {
        $v = trim($v);
        if (\in_array($field, ['firstName', 'lastName', 'company'], true)) {
            [$this->firstName, $this->lastName, $this->company] = $this->parts();
        }
        match ($field) {
            'name' => $this->name = mb_substr($v, 0, 120) ?: $this->address,
            'firstName' => $this->firstName = mb_substr($v, 0, 80),
            'lastName' => $this->lastName = mb_substr($v, 0, 80),
            'company' => $this->company = mb_substr($v, 0, 120),
            'phone' => $this->phone = mb_substr($v, 0, 40),
            'birthday' => $this->birthday = mb_substr($v, 0, 11),
            'note' => $this->note = mb_substr($v, 0, 4000),
            default => null,
        };
        if (\in_array($field, ['firstName', 'lastName', 'company'], true)) {
            $this->name = mb_substr(trim($this->firstName.' '.$this->lastName) ?: $this->company, 0, 120) ?: $this->address;
        }
        $this->auto = false;
        $this->updatedBy = $by;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function showsBirthdayFor(Member $m): bool { return \in_array($m->getId(), $this->bdayShow, true); }

    public function setBirthdayFor(Member $m, bool $on): void
    {
        $ids = array_values(array_diff($this->bdayShow, [(int) $m->getId()]));
        if ($on) {
            $ids[] = (int) $m->getId();
        }
        $this->bdayShow = $ids;
    }

    /**
     * Geburtstag lesen: [Tag, Monat, Jahr|null], unmögliche Daten ergeben null.
     *
     * @return array{0: int, 1: int, 2: ?int}|null
     */
    public static function parseBirthday(string $s): ?array
    {
        if (!preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})?$/', trim($s), $m)) {
            return null;
        }
        $d = (int) $m[1];
        $mo = (int) $m[2];
        $y = !empty($m[3]) ? (int) $m[3] : null;
        if ($mo < 1 || $mo > 12 || $d < 1 || $d > [31, 29, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31][$mo - 1]) {
            return null;
        }
        if (null !== $y && ($y > (int) date('Y') || $y < 1900 || !checkdate($mo, $d, $y))) {
            return null;
        }

        return [$d, $mo, $y];
    }
}
