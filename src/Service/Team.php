<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Contact;
use App\Entity\Invitation;
use App\Entity\Member;
use App\Entity\Note;
use App\Entity\NoteShare;
use App\Entity\SharedAccess;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Single oder Team ergibt sich aus der Zahl der Personen: Mitglieder und offene Einladungen.
 * Wer zu zweit oder mehr ist, arbeitet im Team; bleibt nur eine Person, ist der Workspace Single.
 */
final class Team
{
    public const KEEP = 'keep';
    public const DELETE = 'delete';

    public function __construct(private readonly EntityManagerInterface $em) {}

    public function people(): int
    {
        return $this->em->getRepository(Member::class)->count([]) + $this->em->getRepository(Invitation::class)->count(['resetFor' => null]);
    }

    public function isSingle(): bool
    {
        return $this->people() < 2;
    }

    /** Bleibt nach dem Entfernen einer Person nur noch eine? */
    public function shrinksToOne(): bool
    {
        return 2 === $this->people();
    }

    /**
     * Was wird geteilt, wenn nach dem Entfernen von $gone nur noch eine Person bleibt?
     * Null, wenn danach noch ein Team bleibt oder es nichts zu entscheiden gibt.
     *
     * @return array{notes: int, contacts: int}|null
     */
    public function shrinkQuestion(?Member $gone): ?array
    {
        if (!$this->shrinksToOne()) {
            return null;
        }
        $notes = \count($this->notesFrom($gone));
        $contacts = $this->em->getRepository(Contact::class)->count(['owner' => null, 'deleted' => false]);

        return $notes + $contacts > 0 ? ['notes' => $notes, 'contacts' => $contacts] : null;
    }

    /**
     * Es bleibt nur $stay: Gemeinsame Postfächer werden abgeschaltet. Gemeinsame Kontakte und Notizen von $gone, die $stay sehen konnte,
     * gehen an $stay über oder werden gelöscht. Eigene Notizen von $stay sind danach nicht mehr geteilt.
     */
    public function shrink(?Member $gone, Member $stay, string $choice): void
    {
        $keep = self::KEEP === $choice;
        $touched = [];
        foreach ($this->notesFrom($gone) as $n) {
            $touched[] = $n;
            if ($keep) {
                $n->setOwner($stay);
                $n->setSharedAll(false);
            } else {
                $this->em->remove($n);
            }
        }
        foreach ($this->em->getRepository(Note::class)->findBy(['owner' => $stay, 'sharedAll' => true]) as $n) {
            $n->setSharedAll(false);
        }
        foreach ($this->em->getRepository(NoteShare::class)->findAll() as $s) {
            $this->em->remove($s);
        }
        // Gemeinsame Postfächer werden abgeschaltet: niemand hat mehr Zugriff, sie bleiben aber erhalten
        foreach ($this->em->getRepository(SharedAccess::class)->findAll() as $s) {
            $this->em->remove($s);
        }
        foreach ($this->em->getRepository(Contact::class)->findBy(['owner' => null]) as $c) {
            $touched[] = $c;
            if (!$keep || $c->isDeleted()) {
                $this->em->remove($c);
                continue;
            }
            // Gibt es die Adresse schon privat, bleibt der private Kontakt
            $own = $this->em->getRepository(Contact::class)->findOneBy(['owner' => $stay, 'address' => $c->getAddress()]);
            if (null !== $own && !$own->isDeleted()) {
                $this->em->remove($c);
            } else {
                if (null !== $own) {
                    $this->em->remove($own);
                }
                $c->setOwner($stay);
            }
        }
        $this->em->flush();
        // Verweise auf $gone (zuletzt bearbeitet von …) löst die Datenbank beim Entfernen selbst
        foreach ($touched as $x) {
            if ($this->em->contains($x)) {
                $this->em->detach($x);
            }
        }
    }

    /** @return list<Note> Notizen von $gone, die geteilt sind */
    private function notesFrom(?Member $gone): array
    {
        if (null === $gone) {
            return [];
        }
        $out = [];
        foreach ($this->em->getRepository(Note::class)->findBy(['owner' => $gone]) as $n) {
            if ($n->isSharedAll() || $this->em->getRepository(NoteShare::class)->count(['note' => $n]) > 0) {
                $out[] = $n;
            }
        }

        return $out;
    }
}
