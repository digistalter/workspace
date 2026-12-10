<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\MailAccount;
use App\Entity\Member;
use App\Entity\Invitation;
use App\Entity\SharedAccess;
use App\Mail\MailService;
use App\Mail\Providers;
use App\Service\Audit;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Administration: gemeinsame Postfächer und Konten, die der Admin für jemanden einrichtet.
 * Eigene und übergebene Konten der Nutzer sieht der Admin nicht.
 */
#[Route('/api/admin')]
final class AdminMailController extends ApiBase
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly MailService $mail, private readonly Audit $audit) {}

    #[Route('/shared', methods: ['GET'])]
    public function shared(): JsonResponse
    {
        return new JsonResponse(array_map(fn (MailAccount $a) => $this->sharedJson($a), $this->em->getRepository(MailAccount::class)->findBy(['kind' => MailAccount::SHARED], ['id' => 'ASC'])));
    }

    /** @return array<string, mixed> */
    private function sharedJson(MailAccount $a): array
    {
        return ['id' => $a->getId(), 'name' => $a->getName(), 'address' => $a->getAddress(), 'displayName' => $a->getDisplayName(), 'error' => $a->getError(), 'avatar' => $a->getAvatar(),
            'members' => array_map(static fn (Member $m) => $m->getId(), $this->mail->team($a)),
            'invited' => array_values(array_map(static fn (Invitation $i) => $i->getId(), array_filter($this->invitations(), static fn (Invitation $i) => \in_array($a->getId(), $i->getSharedBoxes(), true)))),
            'server' => ['imapHost' => $a->getImapHost(), 'imapPort' => $a->getImapPort(), 'imapSecurity' => $a->getImapSecurity(), 'smtpHost' => $a->getSmtpHost(), 'smtpPort' => $a->getSmtpPort(), 'smtpSecurity' => $a->getSmtpSecurity(), 'login' => $a->getLogin()]];
    }

    #[Route('/shared', methods: ['POST'])]
    public function createShared(Request $r): JsonResponse
    {
        if (null !== ($stop = $this->teamOnly())) {
            return $stop;
        }
        $b = $this->body($r);
        $a = $this->newAccount($b, null, MailAccount::SHARED);
        if (\is_string($a)) {
            return $this->fail($a);
        }
        $a->setDisplayName(trim((string) ($b['displayName'] ?? '')) ?: $a->getName());
        $this->em->persist($a);
        $this->setTeam($a, (array) ($b['members'] ?? []));
        $this->em->flush();
        $this->setInvited($a, (array) ($b['invited'] ?? []));
        $this->em->flush();
        $this->audit->log($this->me(), 'shared_created', $a->getAddress());

        return new JsonResponse($this->sharedJson($a));
    }

    #[Route('/shared/{id}', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function updateShared(int $id, Request $r): JsonResponse
    {
        if (null !== ($stop = $this->teamOnly())) {
            return $stop;
        }
        $a = $this->em->getRepository(MailAccount::class)->findOneBy(['id' => $id, 'kind' => MailAccount::SHARED]) ?? throw $this->createNotFoundException();
        $b = $this->body($r);
        if (!empty($b['displayName'])) { $a->setDisplayName(trim((string) $b['displayName'])); }
        if (null !== $error = $this->change($a, $b)) {
            return $this->fail($error);
        }
        if (isset($b['members'])) {
            $this->setTeam($a, (array) $b['members']);
        }
        if (isset($b['invited'])) {
            $this->setInvited($a, (array) $b['invited']);
        }
        $this->em->flush();

        return new JsonResponse($this->sharedJson($a));
    }

    #[Route('/shared/{id}', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function removeShared(int $id, \App\Service\Avatars $avatars): JsonResponse
    {
        if (null !== ($stop = $this->teamOnly())) {
            return $stop;
        }
        $a = $this->em->getRepository(MailAccount::class)->findOneBy(['id' => $id, 'kind' => MailAccount::SHARED]) ?? throw $this->createNotFoundException();
        $this->audit->log($this->me(), 'shared_removed', $a->getAddress());
        $avatars->remove($a);
        $this->em->remove($a);
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    /** @param list<mixed>|array<mixed> $ids */
    private function setTeam(MailAccount $a, array $ids): void
    {
        $ids = array_map('intval', $ids);
        foreach ($this->em->getRepository(SharedAccess::class)->findBy(['account' => $a]) as $s) {
            if (!\in_array($s->getMember()->getId(), $ids, true)) {
                $this->em->remove($s);
            } else {
                $ids = array_diff($ids, [$s->getMember()->getId()]);
            }
        }
        foreach ($ids as $mid) {
            $m = $this->em->find(Member::class, $mid);
            if ($m) {
                $this->em->persist(new SharedAccess($a, $m));
            }
        }
    }

    /** @return list<Invitation> offene Einladungen neuer Personen */
    private function invitations(): array
    {
        return array_values(array_filter($this->em->getRepository(Invitation::class)->findAll(), static fn (Invitation $i) => null === $i->getResetFor()));
    }

    /** @param array<mixed> $ids Eingeladene, die Zugriff bekommen sollen */
    private function setInvited(MailAccount $a, array $ids): void
    {
        $ids = array_map('intval', $ids);
        foreach ($this->invitations() as $i) {
            $boxes = array_values(array_diff($i->getSharedBoxes(), [(int) $a->getId()]));
            $i->setSharedBoxes(\in_array($i->getId(), $ids, true) ? [...$boxes, (int) $a->getId()] : $boxes);
        }
    }

    /** Persönliche Postfächer aller Personen (richtet nur der Admin ein) */
    #[Route('/accounts', methods: ['GET'])]
    public function personal(): JsonResponse
    {
        $list = array_filter($this->em->getRepository(MailAccount::class)->findBy([], ['position' => 'ASC', 'id' => 'ASC']), static fn (MailAccount $a) => !$a->isShared());

        return new JsonResponse(array_values(array_map(fn (MailAccount $a) => ['owner' => $a->getOwner()?->getId(), 'invitation' => $a->getInvitation()?->getId()] + $this->boxJson($a), $list)));
    }

    #[Route('/members/{id}/accounts', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function createPersonal(int $id, Request $r): JsonResponse
    {
        $m = $this->em->find(Member::class, $id) ?? throw $this->createNotFoundException();
        $b = $this->body($r);
        $a = $this->newAccount($b, $m, MailAccount::PROTECTED);
        if (\is_string($a)) {
            return $this->fail($a);
        }
        $a->setDisplayName($m->getName());
        $a->setSetupBy($this->me());
        $a->setPosition(\count($this->mail->accounts($m)));
        $this->em->persist($a);
        $this->em->flush();
        $this->audit->log($this->me(), 'account_protected', $m->getName());

        return new JsonResponse(['owner' => $m->getId()] + $this->boxJson($a));
    }

    /** Postfach für eine eingeladene Person vorbereiten */
    #[Route('/invitations/{id}/accounts', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function createInvited(int $id, Request $r): JsonResponse
    {
        if (null !== ($stop = $this->teamOnly())) {
            return $stop;
        }
        $inv = $this->em->find(Invitation::class, $id);
        if (null === $inv || null !== $inv->getResetFor()) {
            throw $this->createNotFoundException();
        }
        $a = $this->newAccount($this->body($r), null, MailAccount::PROTECTED);
        if (\is_string($a)) {
            return $this->fail($a);
        }
        $a->setInvitation($inv);
        $a->setDisplayName($inv->getName());
        $a->setSetupBy($this->me());
        $this->em->persist($a);
        $this->em->flush();

        return new JsonResponse(['owner' => null, 'invitation' => $id] + $this->boxJson($a));
    }

    #[Route('/invitations/{id}/accounts/{aid}', methods: ['PATCH'], requirements: ['id' => '\d+', 'aid' => '\d+'])]
    public function updateInvited(int $id, int $aid, Request $r): JsonResponse
    {
        if (null !== ($stop = $this->teamOnly())) {
            return $stop;
        }
        $a = $this->em->getRepository(MailAccount::class)->findOneBy(['id' => $aid, 'invitation' => $id]) ?? throw $this->createNotFoundException();
        if (null !== $error = $this->change($a, $this->body($r))) {
            return $this->fail($error);
        }
        $this->em->flush();

        return new JsonResponse(['owner' => null, 'invitation' => $id] + $this->boxJson($a));
    }

    #[Route('/invitations/{id}/accounts/{aid}', methods: ['DELETE'], requirements: ['id' => '\d+', 'aid' => '\d+'])]
    public function removeInvited(int $id, int $aid): JsonResponse
    {
        if (null !== ($stop = $this->teamOnly())) {
            return $stop;
        }
        $a = $this->em->getRepository(MailAccount::class)->findOneBy(['id' => $aid, 'invitation' => $id]) ?? throw $this->createNotFoundException();
        $this->em->remove($a);
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/members/{id}/accounts/{aid}', methods: ['PATCH'], requirements: ['id' => '\d+', 'aid' => '\d+'])]
    public function updatePersonal(int $id, int $aid, Request $r): JsonResponse
    {
        $a = $this->personalAccount($id, $aid);
        if (null !== $error = $this->change($a, $this->body($r))) {
            return $this->fail($error);
        }
        $this->em->flush();

        return new JsonResponse(['owner' => $id] + $this->boxJson($a));
    }

    #[Route('/members/{id}/accounts/{aid}', methods: ['DELETE'], requirements: ['id' => '\d+', 'aid' => '\d+'])]
    public function removePersonal(int $id, int $aid): JsonResponse
    {
        $a = $this->personalAccount($id, $aid);
        $this->audit->log($this->me(), 'account_removed', $a->getAddress());
        $this->em->remove($a);
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    private function personalAccount(int $id, int $aid): MailAccount
    {
        $a = $this->em->getRepository(MailAccount::class)->findOneBy(['id' => $aid, 'owner' => $id]);
        if (null === $a || $a->isShared()) {
            throw $this->createNotFoundException();
        }

        return $a;
    }

    /** @return array<string, mixed> */
    private function boxJson(MailAccount $a): array
    {
        return ['id' => $a->getId(), 'name' => $a->getName(), 'address' => $a->getAddress(), 'error' => $a->getError(),
            'server' => ['imapHost' => $a->getImapHost(), 'imapPort' => $a->getImapPort(), 'imapSecurity' => $a->getImapSecurity(), 'smtpHost' => $a->getSmtpHost(), 'smtpPort' => $a->getSmtpPort(), 'smtpSecurity' => $a->getSmtpSecurity(), 'login' => $a->getLogin()]];
    }

    /**
     * Name, Server und Passwort ändern; bei neuen Zugangsdaten wird die Verbindung geprüft.
     *
     * @param array<string, mixed> $b
     */
    private function change(MailAccount $a, array $b): ?string
    {
        if (!empty($b['name'])) { $a->setName(mb_substr(trim((string) $b['name']), 0, 80)); }
        $serverChanged = !empty($b['imapHost']) && [(string) $b['imapHost'], (int) ($b['imapPort'] ?? 993), (string) ($b['imapSecurity'] ?? 'ssl'), (string) ($b['smtpHost'] ?? ''), (int) ($b['smtpPort'] ?? 465), (string) ($b['smtpSecurity'] ?? 'ssl'), (string) ($b['login'] ?? '')]
            !== [$a->getImapHost(), $a->getImapPort(), $a->getImapSecurity(), $a->getSmtpHost(), $a->getSmtpPort(), $a->getSmtpSecurity(), $a->getLogin()];
        if ($serverChanged) {
            $a->setServer((string) $b['imapHost'], (int) ($b['imapPort'] ?? 993), (string) ($b['imapSecurity'] ?? 'ssl'), (string) ($b['smtpHost'] ?? ''), (int) ($b['smtpPort'] ?? 465), (string) ($b['smtpSecurity'] ?? 'ssl'), (string) ($b['login'] ?? $a->getAddress()) ?: $a->getAddress());
        }
        if (!empty($b['password'])) {
            $a->setPassword((string) $b['password']);
        }
        if ($serverChanged || !empty($b['password'])) {
            $error = $this->mail->checkServers($a) ?? $this->mail->gateway($a)->test($a);
            if (null !== $error) {
                return $error;
            }
            $a->ok();
        }

        return null;
    }

    /** @param array<string, mixed> $b */
    private function newAccount(array $b, ?Member $owner, string $kind): MailAccount|string
    {
        $address = trim((string) ($b['address'] ?? ''));
        if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
            return 'Bitte gib eine gültige E-Mail-Adresse ein.';
        }
        if (null !== $this->em->getRepository(MailAccount::class)->findOneBy(['address' => $address, 'kind' => MailAccount::SHARED])) {
            return 'Für diese Adresse gibt es schon ein gemeinsames Postfach.';
        }
        $p = Providers::detect($address);
        if ($p['refused'] ?? false) {
            return 'Microsoft-Konten (Outlook, Hotmail) lassen sich nicht einbinden.';
        }
        $a = new MailAccount($owner, $kind, trim((string) ($b['name'] ?? '')) ?: (string) strstr($address, '@', true), $address, '');
        if (!empty($b['imapHost'])) {
            $a->setServer((string) $b['imapHost'], (int) ($b['imapPort'] ?? 993), (string) ($b['imapSecurity'] ?? 'ssl'), (string) ($b['smtpHost'] ?? ''), (int) ($b['smtpPort'] ?? 465), (string) ($b['smtpSecurity'] ?? 'ssl'), ((string) ($b['login'] ?? '') ?: $address));
        } elseif (null !== $p) {
            $a->setServer($p['imap'][0], $p['imap'][1], $p['imap'][2], $p['smtp'][0], $p['smtp'][1], $p['smtp'][2], $address);
        } else {
            $d = substr((string) strrchr($address, '@'), 1);
            $a->setServer('imap.'.$d, 993, 'ssl', 'smtp.'.$d, 465, 'ssl', $address);
        }
        $a->setPassword((string) ($b['password'] ?? ''));

        return $this->mail->checkServers($a) ?? $this->mail->gateway($a)->test($a) ?? $a;
    }
}
