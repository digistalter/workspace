<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Event;
use App\Entity\EventAttendee;
use App\Entity\Invitation;
use App\Entity\Member;
use App\Entity\MemberSession;
use App\Entity\WorkspaceSettings;
use App\Install\InstallState;
use App\Service\Audit;
use App\Service\Backup;
use App\Service\Codes;
use App\Service\Team;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** Administration → Workspace: Nutzer, Einladungen, Feiertage, Aufbewahrung, Status. Nur für Admins (siehe security.yaml). */
#[Route('/api/admin')]
final class AdminController extends ApiBase
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Connection $db, private readonly Audit $audit) {}

    #[Route('/workspace', methods: ['GET'])]
    public function workspace(): JsonResponse
    {
        /** @var Team $team */
        $team = $this->container->get(Team::class);
        $ws = $this->settings();
        $members = $this->em->getRepository(Member::class)->findBy([], ['id' => 'ASC']);
        $invites = array_values(array_filter($this->em->getRepository(Invitation::class)->findBy([], ['id' => 'ASC']), static fn (Invitation $i) => null === $i->getResetFor()));

        return new JsonResponse([
            'name' => $ws->getName(), 'accent' => $ws->getAccent(), 'accents' => \App\Service\Theme::PRESETS, 'themeCss' => \App\Service\Theme::css($ws->getAccent()), 'holidayState' => $ws->getHolidayState(), 'retentionYears' => $ws->getRetentionYears(),
            'states' => WorkspaceSettings::STATES, 'colors' => Member::COLORS, 'maxPeople' => Member::MAX_PEOPLE, 'single' => $team->isSingle(),
            // Bleibt nach dem Entfernen nur noch eine Person: was ist zu entscheiden?
            'lastOther' => $team->shrinksToOne(), 'shrinkInvitation' => $team->shrinkQuestion(null),
            'shrinkMembers' => (object) array_filter(array_combine(array_map(static fn (Member $m) => (string) $m->getId(), $members), array_map(static fn (Member $m) => $team->shrinkQuestion($m), $members))),
            'members' => array_map(fn (Member $m) => $this->memberJson($m) + ['signature' => $m->getSignature()], $members),
            'invitations' => array_map(static fn (Invitation $i) => ['id' => $i->getId(), 'name' => $i->getName(), 'first' => explode(' ', $i->getName())[0], 'signature' => $i->getSignature(), 'color' => $i->getColor(), 'expiresAt' => $i->getExpiresAt()->format(DATE_ATOM), 'expired' => $i->isExpired()], $invites),
        ]);
    }

    #[Route('/settings', methods: ['PUT'])]
    public function settingsUpdate(Request $req): JsonResponse
    {
        $b = $this->body($req);
        $ws = $this->settings();
        if (\array_key_exists('holidayState', $b)) {
            try {
                $ws->setHolidayState((string) $b['holidayState']);
            } catch (\InvalidArgumentException) {
                return $this->fail('Unbekanntes Bundesland.');
            }
        }
        if (isset($b['accent'])) {
            if (!\App\Service\Theme::valid(strtolower((string) $b['accent']))) {
                return $this->fail('Bitte wähle eine Farbe.');
            }
            $ws->setAccent((string) $b['accent']);
        }
        if (isset($b['retentionYears'])) {
            $ws->setRetentionYears((int) $b['retentionYears']);
        }
        $this->em->flush();
        // Was sich geändert hat, steht im Protokoll (accent, holidayState, retentionYears oder name)
        foreach (['accent', 'holidayState', 'retentionYears', 'name'] as $k) {
            if (isset($b[$k])) {
                $this->audit->log($this->me(), 'workspace_settings', $k);
            }
        }

        return $this->workspace();
    }

    #[Route('/invitations', methods: ['POST'])]
    public function invite(Request $req): JsonResponse
    {
        $b = $this->body($req);
        $name = trim((string) ($b['name'] ?? ''));
        $color = \in_array($b['color'] ?? '', Member::COLORS, true) ? (string) $b['color'] : Member::COLORS[1];
        $role = 'admin' === ($b['role'] ?? '') ? Member::ROLE_ADMIN : Member::ROLE_USER;
        if ('' === $name) {
            return $this->fail('Bitte gib einen Namen ein.');
        }
        $used = $this->em->getRepository(Member::class)->count([]) + \count(array_filter($this->em->getRepository(Invitation::class)->findAll(), static fn (Invitation $i) => null === $i->getResetFor() && !$i->isExpired()));
        if ($used >= Member::MAX_PEOPLE) {
            return $this->fail('Der Workspace ist voll.');
        }
        $token = Codes::token();
        $inv = new Invitation(mb_substr($name, 0, 80), $color, $role, $token);
        $this->em->persist($inv);
        $this->em->flush();
        $this->audit->log($this->me(), 'invitation_created', $name);

        return new JsonResponse(['link' => $req->getSchemeAndHttpHost().'/einladung/'.$token, 'expiresAt' => $inv->getExpiresAt()->format(DATE_ATOM)]);
    }

    /** Signatur für eine eingeladene Person vorab festlegen */
    #[Route('/invitations/{id}', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function updateInvitation(int $id, Request $req): JsonResponse
    {
        $inv = $this->em->find(Invitation::class, $id) ?? throw $this->createNotFoundException();
        $b = $this->body($req);
        if (isset($b['signature'])) {
            $inv->setSignature((string) $b['signature']);
        }
        $this->em->flush();

        return new JsonResponse(['id' => $inv->getId(), 'signature' => $inv->getSignature()]);
    }

    #[Route('/invitations/{id}', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function uninvite(int $id, Request $req, Team $team): JsonResponse
    {
        $inv = $this->em->find(Invitation::class, $id);
        if ($inv && null === $inv->getResetFor()) {
            if (null !== ($ask = $this->askShrink($team, null, $req))) {
                return $ask;
            }
        }
        if ($inv) {
            $this->em->remove($inv);
            $this->em->flush();
            $this->audit->log($this->me(), 'invitation_removed', $inv->getName());
        }

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/members/{id}', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function update(int $id, Request $req): JsonResponse
    {
        $m = $this->em->find(Member::class, $id) ?? throw $this->createNotFoundException();
        $b = $this->body($req);
        if (isset($b['name']) && '' !== trim((string) $b['name'])) {
            $m->setName(mb_substr(trim((string) $b['name']), 0, 80));
        }
        if (isset($b['color']) && \in_array($b['color'], Member::COLORS, true)) {
            $m->setColor((string) $b['color']);
        }
        $sigOnly = isset($b['signature']) && 1 === \count($b);
        if (isset($b['signature'])) {
            $m->setSignature((string) $b['signature']);
        }
        if (isset($b['role'])) {
            $role = 'admin' === $b['role'] ? Member::ROLE_ADMIN : Member::ROLE_USER;
            if (Member::ROLE_USER === $role && $m->isAdmin() && $this->adminCount() <= 1) {
                return $this->fail($m->getFirstName().' ist der einzige Admin. Mach zuerst jemand anderen zum Admin.');
            }
            $m->setRole($role);
        }
        $this->em->flush();
        $this->audit->log($this->me(), $sigOnly ? 'signature_updated' : 'member_updated', $m->getName());

        return new JsonResponse($this->memberJson($m) + ['signature' => $m->getSignature()]);
    }

    /** Zugang zurücksetzen: Passwort und Zwei-Faktor neu über einen Link, die Daten bleiben. */
    #[Route('/members/{id}/reset', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function reset(int $id, Request $req): JsonResponse
    {
        $m = $this->em->find(Member::class, $id) ?? throw $this->createNotFoundException();
        $this->dropSessions($m);
        $m->setPassword('!');
        $m->setTotpSecret(null);
        $m->setBackupCodes([]);
        foreach ($this->em->getRepository(Invitation::class)->findBy(['resetFor' => $m]) as $old) {
            $this->em->remove($old);
        }
        $token = Codes::token();
        $this->em->persist(new Invitation($m->getName(), $m->getColor(), $m->getRole(), $token, $m));
        $this->em->flush();
        $this->audit->log($this->me(), 'access_reset', $m->getName());

        return new JsonResponse(['link' => $req->getSchemeAndHttpHost().'/einladung/'.$token]);
    }

    #[Route('/members/{id}', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function remove(int $id, Request $req, Team $team, \App\Service\Avatars $avatars, \App\Notes\NoteContent $notes): JsonResponse
    {
        $m = $this->em->find(Member::class, $id) ?? throw $this->createNotFoundException();
        if ($m->isAdmin() && $this->adminCount() <= 1) {
            return $this->fail('Der einzige Admin kann nicht entfernt werden.');
        }
        if ($m === $this->me()) {
            return $this->fail('Du kannst dich nicht selbst entfernen.');
        }
        if (null !== ($ask = $this->askShrink($team, $m, $req))) {
            return $ask;
        }
        // Gemeinsame Termine (mit Eingeladenen, noch nicht vorbei) übernimmt die gewählte Person
        $heir = $this->em->find(Member::class, $req->query->getInt('takeover'));
        foreach ($this->sharedEvents($m) as $e) {
            if (null === $heir || $heir === $m) {
                break;
            }
            $e->setOwner($heir);
            foreach ($this->em->getRepository(EventAttendee::class)->findBy(['event' => $e, 'member' => $heir]) as $own) {
                $this->em->remove($own);
            }
        }
        // Aufgaben bleiben im Team: Vergebenes übernimmt die gewählte Person (sonst wer es erledigt),
        // Zugeteiltes geht an die vergebende Person zurück, Unteraufgaben werden frei
        foreach ($this->em->getRepository(\App\Entity\Task::class)->findAll() as $t) {
            if (!$t->involves($m)) {
                continue;
            }
            $t->forget($m);
            if ($t->getOwner() === $m && $t->getAssignee() !== $m) {
                $t->setOwner(null !== $heir && $heir !== $m ? $heir : $t->getAssignee());
            } elseif ($t->getAssignee() === $m && $t->getOwner() !== $m) {
                $t->setAssignee($t->getOwner(), $t->getOwner());
                $t->notify($t->getOwner(), 'back', null);
            }
        }
        $this->em->flush();
        $this->dropSessions($m);
        $name = $m->getName();
        $avatars->remove($m);
        foreach ($this->em->getRepository(\App\Entity\Note::class)->findBy(['owner' => $m]) as $note) {
            $notes->removeImages($note);
        }
        $this->em->remove($m);
        $this->em->flush();
        $this->audit->log($this->me(), 'member_removed', $name);

        return new JsonResponse(['ok' => true]);
    }

    /** Wie viele gemeinsame Termine müsste jemand übernehmen? */
    #[Route('/members/{id}/shared-events', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function sharedEventCount(int $id): JsonResponse
    {
        $m = $this->em->find(Member::class, $id) ?? throw $this->createNotFoundException();

        return new JsonResponse(['count' => \count($this->sharedEvents($m))]);
    }

    /** @return list<Event> */
    private function sharedEvents(Member $m): array
    {
        return $this->em->createQuery('SELECT DISTINCT e FROM '.Event::class.' e JOIN '.EventAttendee::class.' a WITH a.event = e WHERE e.owner = :m AND e.cancelledAt IS NULL AND (e.endsAt >= :now OR e.recurrence <> :none)')
            ->setParameters(['m' => $m, 'now' => new \DateTimeImmutable(), 'none' => ''])->getResult();
    }

    #[Route('/status', methods: ['GET'])]
    public function status(Request $req, Backup $backup, InstallState $state, \Symfony\Component\HttpKernel\KernelInterface $kernel): JsonResponse
    {
        $ws = $this->settings();
        $last = $backup->list()[0] ?? null;
        $free = @disk_free_space($state->projectDir());
        $dbSize = (int) $this->db->fetchOne('SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.tables WHERE table_schema = DATABASE()');

        return new JsonResponse([
            'cron' => $ws->getLastCronRun()?->format(DATE_ATOM),
            'backup' => $ws->getLastBackup()?->format(DATE_ATOM),
            'backupSize' => $last ? filesize($last) : null,
            'backupCount' => \count($backup->list()),
            'https' => $req->isSecure(),
            'diskFree' => false === $free ? null : (int) $free,
            'dbSize' => $dbSize,
            'admins' => $this->adminCount(),
            'cronUrl' => $req->getSchemeAndHttpHost().'/cron/'.$state->cronSecret(),
            'version' => $kernel instanceof \App\Kernel ? $kernel->version() : '',
        ]);
    }

    /**
     * Bleibt nach dem Entfernen nur noch eine Person, wird der Workspace Single.
     * Gibt es Geteiltes, muss vorher feststehen, ob es übernommen oder gelöscht wird.
     */
    private function askShrink(Team $team, ?Member $gone, Request $req): ?JsonResponse
    {
        if (!$team->shrinksToOne()) {
            return null;
        }
        $choice = (string) $req->query->get('shared', '');
        $question = $team->shrinkQuestion($gone);
        if (null !== $question && !\in_array($choice, [Team::KEEP, Team::DELETE], true)) {
            return new JsonResponse(['error' => 'Was soll mit dem Geteilten passieren?', 'shrink' => $question], 409);
        }
        $team->shrink($gone, $this->me(), Team::DELETE === $choice ? Team::DELETE : Team::KEEP);

        return null;
    }

    private function settings(): WorkspaceSettings
    {
        return $this->em->find(WorkspaceSettings::class, 1) ?? throw $this->createNotFoundException();
    }

    private function adminCount(): int
    {
        return $this->em->getRepository(Member::class)->count(['role' => Member::ROLE_ADMIN]);
    }

    private function dropSessions(Member $m): void
    {
        foreach ($this->em->getRepository(MemberSession::class)->findBy(['member' => $m]) as $s) {
            $this->db->executeStatement('DELETE FROM sessions WHERE sess_id = ?', [$s->getSessionId()]);
            $this->em->remove($s);
        }
        $this->db->executeStatement('DELETE FROM rememberme_token WHERE username = ?', [$m->getLogin()]);
    }
}
