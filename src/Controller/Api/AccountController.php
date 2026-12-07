<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\AuditEntry;
use App\Entity\MemberSession;
use App\Service\Agent;
use App\Service\Audit;
use App\Service\Codes;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use App\Entity\Passkey;
use App\Entity\WorkspaceSettings;
use App\Security\Passkey\PasskeyService;

/** „Mein Zugang“: Passwort, Notfallcodes, angemeldete Geräte, letzte Ereignisse. */
#[Route('/api/account')]
final class AccountController extends ApiBase
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Connection $db, private readonly Audit $audit) {}

    #[Route('', methods: ['GET'])]
    public function show(Request $req): JsonResponse
    {
        $me = $this->me();
        $current = $req->hasSession() ? $req->getSession()->getId() : '';
        $sessions = array_map(static fn (MemberSession $s) => [
            'id' => $s->getSessionId() === $current ? 'current' : substr(hash('sha256', $s->getSessionId()), 0, 16),
            'device' => Agent::label($s->getAgent()), 'mobile' => Agent::mobile($s->getAgent()),
            'current' => $s->getSessionId() === $current, 'remember' => $s->isRemember(),
            'lastSeen' => $s->getLastSeen()->format(DATE_ATOM), 'since' => $s->getCreatedAt()->format(DATE_ATOM),
        ], $this->em->getRepository(MemberSession::class)->findBy(['member' => $me], ['lastSeen' => 'DESC']));
        usort($sessions, static fn ($a, $b) => $b['current'] <=> $a['current']);
        $events = array_map(static fn (AuditEntry $e) => [
            'event' => $e->getEvent(), 'detail' => $e->getDetail(), 'device' => Agent::label($e->getAgent()), 'at' => $e->getCreatedAt()->format(DATE_ATOM),
        ], $this->em->getRepository(AuditEntry::class)->findBy(['member' => $me], ['createdAt' => 'DESC'], 8));

        return new JsonResponse([
            'login' => $me->getLogin(), 'name' => $me->getName(),
            'totp' => $this->me()->hasTotp(), 'backupCodes' => $me->countBackupCodes(),
            'sessions' => $sessions, 'events' => $events,
        ]);
    }

    #[Route('/password', methods: ['POST'])]
    public function password(Request $req, UserPasswordHasherInterface $hasher): JsonResponse
    {
        $me = $this->me();
        $b = $this->body($req);
        if (!$hasher->isPasswordValid($me, (string) ($b['current'] ?? ''))) {
            return $this->fail('Das bisherige Passwort stimmt nicht.');
        }
        $new = (string) ($b['new'] ?? '');
        if (mb_strlen($new) < 12) {
            return $this->fail('Das neue Passwort braucht mindestens 12 Zeichen.');
        }
        $me->setPassword($hasher->hashPassword($me, $new));
        $this->em->flush();
        $this->audit->log($me, 'password_changed');

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/backup-codes', methods: ['POST'])]
    public function backupCodes(): JsonResponse
    {
        $me = $this->me();
        $codes = Codes::backupCodes();
        $me->setBackupCodes($codes);
        $this->em->flush();
        $this->audit->log($me, 'backup_codes_renewed');

        return new JsonResponse(['codes' => $codes]);
    }

    /** Ein Gerät abmelden (Kennung aus der Liste). */
    #[Route('/sessions/{id}', methods: ['DELETE'], requirements: ['id' => '[a-f0-9]{16}'])]
    public function logoutOne(string $id): JsonResponse
    {
        foreach ($this->em->getRepository(MemberSession::class)->findBy(['member' => $this->me()]) as $s) {
            if (substr(hash('sha256', $s->getSessionId()), 0, 16) === $id) {
                $this->endSession($s);
            }
        }
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    /** Alle anderen Geräte abmelden, auch „Angemeldet bleiben“. */
    #[Route('/sessions', methods: ['DELETE'])]
    public function logoutOthers(Request $req): JsonResponse
    {
        $me = $this->me();
        $current = $req->getSession()->getId();
        foreach ($this->em->getRepository(MemberSession::class)->findBy(['member' => $me]) as $s) {
            if ($s->getSessionId() !== $current) {
                $this->endSession($s);
            }
        }
        $this->db->executeStatement('DELETE FROM rememberme_token WHERE username = ?', [$me->getLogin()]);
        $this->em->flush();
        $this->audit->log($me, 'logout_everywhere');

        return new JsonResponse(['ok' => true]);
    }

    // ---------- Passkeys ----------

    #[Route('/passkeys', methods: ['GET'])]
    public function passkeys(): JsonResponse
    {
        return new JsonResponse(array_map(static fn (Passkey $p) => ['id' => $p->getId(), 'name' => $p->getName(), 'created' => $p->getCreatedAt()->format(DATE_ATOM), 'used' => $p->getLastUsedAt()?->format(DATE_ATOM)], $this->me()->getPasskeys()));
    }

    #[Route('/passkeys/options', methods: ['POST'])]
    public function passkeyOptions(Request $req, PasskeyService $passkeys): JsonResponse
    {
        $ws = $this->em->find(WorkspaceSettings::class, 1);

        return new JsonResponse($passkeys->creationOptions($this->me(), $req, $ws?->getName() ?? 'Workspace'), json: true);
    }

    #[Route('/passkeys', methods: ['POST'])]
    public function addPasskey(Request $req, PasskeyService $passkeys): JsonResponse
    {
        $b = $this->body($req);
        try {
            $p = $passkeys->register($this->me(), $req, (string) json_encode($b['response'] ?? null), (string) ($b['name'] ?? ''));
        } catch (\Throwable) {
            return $this->fail('Der Passkey ließ sich nicht anlegen. Bitte versuche es noch einmal.');
        }
        $this->audit->log($this->me(), 'passkey_added', $p->getName());

        return new JsonResponse(['id' => $p->getId()]);
    }

    #[Route('/passkeys/{id}', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function removePasskey(int $id): JsonResponse
    {
        $me = $this->me();
        $p = $this->em->getRepository(Passkey::class)->findOneBy(['id' => $id, 'member' => $me]) ?? throw $this->createNotFoundException();
        // Ohne App-Code muss mindestens ein Passkey bleiben
        if (!$me->hasTotp() && 1 >= $this->em->getRepository(Passkey::class)->count(['member' => $me])) {
            return $this->fail('Das ist dein einziger zweiter Faktor. Richte zuerst einen weiteren Passkey ein.');
        }
        $this->em->remove($p);
        $this->em->flush();
        $this->audit->log($me, 'passkey_removed', $p->getName());

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/tour', methods: ['POST'])]
    public function tourSeen(): JsonResponse
    {
        $this->me()->setTourSeen(true);
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    private function endSession(MemberSession $s): void
    {
        $this->db->executeStatement('DELETE FROM sessions WHERE sess_id = ?', [$s->getSessionId()]);
        $this->em->remove($s);
    }
}
