<?php

declare(strict_types=1);

namespace App\Contacts;

use App\Entity\Contact;
use App\Entity\MailAccount;
use App\Entity\Member;
use Doctrine\ORM\EntityManagerInterface;

/** Kontakte einer Person: private und gemeinsame zusammengeführt, Sammeln aus Mails, Geburtstage. */
final class ContactService
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    /** @return list<Contact> */
    private function rows(Member $me, bool $withDeleted = false): array
    {
        $qb = $this->em->createQueryBuilder()->select('c')->from(Contact::class, 'c')->where('c.owner = :me OR c.owner IS NULL')->setParameter('me', $me);
        if (!$withDeleted) {
            $qb->andWhere('c.deleted = false');
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Sichtbare Kontakte; gibt es eine Adresse privat und gemeinsam, steht sie einmal da.
     * Fehlende Angaben werden still ergänzt, abweichende als „Doppelt“ markiert.
     *
     * @return list<array{c: Contact, dup: ?Contact}>
     */
    public function visible(Member $me): array
    {
        $shared = [];
        $mine = [];
        foreach ($this->rows($me) as $c) {
            if ($c->isShared()) {
                $shared[$c->getAddress()] = $c;
            } else {
                $mine[$c->getAddress()] = $c;
            }
        }
        $out = [];
        foreach ($shared as $addr => $s) {
            $p = $mine[$addr] ?? null;
            unset($mine[$addr]);
            if (null !== $p && [] === $this->diffs($s, $p, true)) {
                $this->em->remove($p);
                $p = null;
            }
            $out[] = ['c' => $s, 'dup' => $p];
        }
        foreach ($mine as $p) {
            $out[] = ['c' => $p, 'dup' => null];
        }
        $this->em->flush();
        usort($out, static fn ($a, $b) => strcasecmp($a['c']->getName(), $b['c']->getName()));

        return $out;
    }

    /**
     * Abweichende Angaben zwischen gemeinsamem und privatem Kontakt. Mit $fill werden Lücken im gemeinsamen still gefüllt.
     *
     * @return list<string>
     */
    public function diffs(Contact $shared, Contact $mine, bool $fill = false): array
    {
        $d = [];
        foreach (Contact::FIELDS as $f) {
            $p = trim($mine->get($f));
            $s = trim($shared->get($f));
            if ('' === $p || $p === $s) {
                continue;
            }
            if ('' === $s && $fill) {
                $shared->set($f, $p, $mine->getOwner());
                continue;
            }
            $d[] = $f;
        }

        return $d;
    }

    public function find(Member $me, string $address, bool $shared, bool $withDeleted = false): ?Contact
    {
        $c = $this->em->getRepository(Contact::class)->findOneBy(['address' => mb_strtolower(trim($address)), 'owner' => $shared ? null : $me]);

        return null !== $c && ($withDeleted || !$c->isDeleted()) ? $c : null;
    }

    /**
     * Personen sammeln, mit denen man schreibt. Was schon da ist oder gelöscht wurde, bleibt unverändert.
     *
     * @param list<array{name: string, addr: string}> $people
     */
    public function collect(Member $me, MailAccount $from, array $people): void
    {
        $own = array_map(static fn (MailAccount $a) => mb_strtolower($a->getAddress()), $this->em->getRepository(MailAccount::class)->findAll());
        $shared = $from->isShared();
        foreach ($people as $p) {
            $addr = mb_strtolower(trim($p['addr']));
            if (!filter_var($addr, FILTER_VALIDATE_EMAIL) || \in_array($addr, $own, true) || preg_match('/^(no-?reply|mailer-daemon|postmaster)@/', $addr)) {
                continue;
            }
            if (null !== $this->find($me, $addr, true, true) || (!$shared && null !== $this->find($me, $addr, false, true))) {
                continue;
            }
            $c = new Contact($shared ? null : $me, $addr, $p['name'] ?: $addr);
            $c->setAuto(true);
            if ($shared) {
                $c->setSource($from->getName());
            }
            $this->em->persist($c);
            $this->em->flush();
        }
    }

    /**
     * Geburtstage im Zeitraum für den Kalender: private immer, gemeinsame nur auf Wunsch.
     *
     * @return array<string, list<array{name: string, age: ?int, id: int}>>
     */
    public function birthdays(Member $me, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $out = [];
        foreach ($this->rows($me) as $c) {
            $b = Contact::parseBirthday($c->getBirthday());
            if (null === $b || ($c->isShared() && !$c->showsBirthdayFor($me))) {
                continue;
            }
            [$d, $mo, $y] = $b;
            for ($year = (int) $from->format('Y'); $year <= (int) $to->format('Y'); ++$year) {
                // Wer am 29.2. Geburtstag hat, erscheint in Jahren ohne 29.2. am 28.2.
                $day = 2 === $mo && 29 === $d && !checkdate(2, 29, $year) ? 28 : $d;
                $date = new \DateTimeImmutable(\sprintf('%04d-%02d-%02d', $year, $mo, $day));
                if ($date >= $from && $date < $to) {
                    $out[$date->format('Y-m-d')][] = ['name' => $c->getName(), 'age' => null !== $y ? $year - $y : null, 'id' => (int) $c->getId()];
                }
            }
        }

        return $out;
    }
}
