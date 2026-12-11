<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Member;
use App\Entity\MemberSession;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Http\RememberMe\RememberMeDetails;

/**
 * Angemeldete Geräte einer Person: höchstens fünf. Abgelaufene Sitzungen verschwinden von selbst,
 * Abmelden beendet die Sitzung und das „Angemeldet bleiben“ dieses Geräts.
 */
final class Devices
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Connection $db) {}

    /**
     * Noch angemeldete Geräte, zuletzt genutzte zuerst. Mehr als fünf gibt es nie: ältere Geräte
     * (etwa aus der Zeit vor der Grenze) werden abgemeldet, das Gerät $keep bleibt immer.
     *
     * @return list<MemberSession>
     */
    public function of(Member $m, ?string $keep = null): array
    {
        $out = [];
        foreach ($this->em->getRepository(MemberSession::class)->findBy(['member' => $m], ['lastSeen' => 'DESC']) as $s) {
            if (!$s->isAlive()) {
                $this->em->remove($s);
            } elseif ($s->getSessionId() === $keep) {
                array_unshift($out, $s);
            } else {
                $out[] = $s;
            }
        }
        foreach (\array_slice($out, MemberSession::MAX) as $s) {
            $this->end($s);
        }
        $this->em->flush();

        return \array_slice($out, 0, MemberSession::MAX);
    }

    public function isFull(Member $m): bool
    {
        return \count($this->of($m)) >= MemberSession::MAX;
    }

    /** Abmelden: Sitzung und „Angemeldet bleiben“ dieses Geräts enden */
    public function end(MemberSession $s): void
    {
        $this->db->executeStatement('DELETE FROM sessions WHERE sess_id = ?', [$s->getSessionId()]);
        if (null !== $s->getRememberSeries()) {
            $this->db->executeStatement('DELETE FROM rememberme_token WHERE series = ?', [$s->getRememberSeries()]);
        }
        $this->em->remove($s);
    }

    /** Kurze Kennung für die Oberfläche, ohne die Sitzungskennung preiszugeben */
    public static function key(MemberSession $s): string
    {
        return substr(hash('sha256', $s->getSessionId()), 0, 16);
    }

    /** Serie aus dem „Angemeldet bleiben“-Cookie lesen */
    public static function series(?string $cookie): ?string
    {
        if (null === $cookie || '' === $cookie) {
            return null;
        }
        try {
            $parts = explode(':', RememberMeDetails::fromRawCookie($cookie)->getValue());
        } catch (\Throwable) {
            return null;
        }

        return match (\count($parts)) {
            2 => $parts[0],
            4 => $parts[1],
            default => null,
        };
    }

    /** Abgelaufene Einträge aller Personen entfernen (Cronjob) */
    public function cleanup(): int
    {
        $n = 0;
        foreach ($this->em->getRepository(MemberSession::class)->findAll() as $s) {
            if (!$s->isAlive()) {
                $this->em->remove($s);
                ++$n;
            }
        }
        $this->em->flush();

        return $n;
    }
}
