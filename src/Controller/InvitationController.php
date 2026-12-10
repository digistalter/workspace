<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Invitation;
use App\Entity\Member;
use App\Service\Audit;
use App\Service\Codes;
use App\Service\Qr;
use Doctrine\ORM\EntityManagerInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Einladung annehmen (oder Zugang nach einem Zurücksetzen neu einrichten):
 * 1 Benutzername und Passwort, 2 Zwei-Faktor, 3 Notfallcodes.
 */
final class InvitationController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly TotpAuthenticatorInterface $totp,
        private readonly \App\Security\Passkey\PasskeyService $passkeys,
        private readonly Audit $audit,
    ) {}

    /** Optionen zum Anlegen eines Passkeys während der Einladung */
    #[Route('/einladung/{token}/passkey', name: 'invitation_passkey', methods: ['POST'])]
    public function passkeyOptions(string $token, Request $req): Response
    {
        $inv = $this->em->getRepository(Invitation::class)->findOneBy(['tokenHash' => Invitation::hash($token)]);
        $m = $inv instanceof Invitation && !$inv->isExpired() ? $this->em->find(Member::class, (int) $req->getSession()->get('inv_'.$inv->getId().'_member')) : null;
        if (!$m instanceof Member || 2 !== (int) $req->getSession()->get('inv_'.$inv->getId().'_step')) {
            return new JsonResponse(['error' => 'Nicht möglich'], 403);
        }

        return new JsonResponse($this->passkeys->creationOptions($m, $req, $this->em->find(\App\Entity\WorkspaceSettings::class, 1)?->getName() ?? 'Workspace'), json: true);
    }

    #[Route('/einladung/{token}', name: 'invitation', requirements: ['token' => '[A-Za-z0-9_-]{20,64}'], methods: ['GET', 'POST'])]
    public function accept(string $token, Request $req): Response
    {
        $inv = $this->em->getRepository(Invitation::class)->findOneBy(['tokenHash' => Invitation::hash($token)]);
        if (!$inv instanceof Invitation || $inv->isExpired()) {
            return $this->render('invite/invalid.html.twig', [], new Response('', 410));
        }
        $s = $req->getSession();
        $key = 'inv_'.$inv->getId();
        $st = (int) $s->get($key.'_step', 1);
        $reset = $inv->getResetFor();
        $error = null;
        $view = ['step' => $st, 'total' => 3, 'inv' => $inv, 'reset' => $reset];

        if (1 === $st) {
            if ($req->isMethod('POST')) {
                $login = $reset ? $reset->getLogin() : mb_strtolower(trim((string) $req->request->get('login')));
                $pw = (string) $req->request->get('password');
                $taken = !$reset && null !== $this->em->getRepository(Member::class)->findOneBy(['login' => $login]);
                $full = !$reset && $this->em->getRepository(Member::class)->count([]) >= ($this->em->find(\App\Entity\WorkspaceSettings::class, 1)?->maxPeople() ?? Member::MAX_PEOPLE);
                $error = match (true) {
                    $full => 'Der Workspace ist voll. Bitte wende dich an deinen Admin.',
                    !preg_match('/^[a-z0-9._-]{2,40}$/', $login) => 'Der Benutzername darf nur Kleinbuchstaben, Ziffern, Punkt, Minus und Unterstrich enthalten.',
                    $taken => 'Dieser Benutzername ist schon vergeben.',
                    mb_strlen($pw) < 12 => 'Das Passwort braucht mindestens 12 Zeichen.',
                    $pw !== (string) $req->request->get('password2') => 'Die Passwörter stimmen nicht überein.',
                    default => null,
                };
                if (null === $error) {
                    $m = $reset ?? new Member($inv->getName(), $login, $inv->getColor(), $inv->getRole());
                    $m->setPassword($this->hasher->hashPassword($m, $pw));
                    $m->setTotpSecret(null);
                    $m->setBackupCodes([]);
                    $this->em->persist($m);
                    $this->em->flush();
                    if (!$reset) {
                        $this->takeOver($inv, $m);
                    }
                    $s->set($key.'_member', $m->getId());
                    $s->set($key.'_step', 2);

                    return $this->redirectToRoute('invitation', ['token' => $token]);
                }
            }
            $view['suggest'] = $reset ? $reset->getLogin() : mb_strtolower(preg_replace('/[^a-z0-9]/i', '', explode(' ', $inv->getName())[0]) ?? '');
        } else {
            $m = $this->em->find(Member::class, (int) $s->get($key.'_member'));
            if (!$m instanceof Member) {
                $s->set($key.'_step', 1);

                return $this->redirectToRoute('invitation', ['token' => $token]);
            }
            if (2 === $st) {
                if (!$s->has($key.'_totp')) {
                    $s->set($key.'_totp', $this->totp->generateSecret());
                }
                $m->setTotpSecret((string) $s->get($key.'_totp'));
                $this->em->flush();
                // Stattdessen Passkey: dann gibt es keinen App-Code
                if ($req->isMethod('POST') && '' !== (string) $req->request->get('passkey')) {
                    try {
                        $this->passkeys->register($m, $req, (string) $req->request->get('passkey'), 'Passkey');
                        $m->setTotpSecret(null);
                        $s->remove($key.'_totp');
                        $this->em->flush();
                        $s->set($key.'_step', 3);

                        return $this->redirectToRoute('invitation', ['token' => $token]);
                    } catch (\Throwable) {
                        $error = 'Der Passkey ließ sich nicht anlegen. Bitte versuche es noch einmal.';
                    }
                } elseif ($req->isMethod('POST')) {
                    if ($this->totp->checkCode($m, preg_replace('/\D/', '', (string) $req->request->get('code')) ?? '')) {
                        $s->set($key.'_step', 3);

                        return $this->redirectToRoute('invitation', ['token' => $token]);
                    }
                    $error = 'Der Code stimmt nicht. Prüfe, ob die Uhrzeit auf dem Handy stimmt.';
                }
                $view['qr'] = Qr::svg($this->totp->getQRContent($m));
                $view['secret'] = trim(chunk_split((string) $s->get($key.'_totp'), 4, ' '));
            } else {
                if (!$s->has($key.'_codes')) {
                    $codes = Codes::backupCodes();
                    $m->setBackupCodes($codes);
                    $this->em->flush();
                    $s->set($key.'_codes', $codes);
                }
                if ($req->isMethod('POST') && $req->request->get('saved')) {
                    foreach (['_step', '_member', '_totp', '_codes'] as $k) {
                        $s->remove($key.$k);
                    }
                    $this->audit->log($m, $reset ? 'access_reset_done' : 'invitation_accepted', $m->getName());
                    $this->em->remove($inv);
                    $this->em->flush();

                    return $this->redirectToRoute('app_login');
                }
                $view['codes'] = $s->get($key.'_codes');
            }
        }

        return $this->render('invite/step.html.twig', $view + ['error' => $error]);
    }

    /** Was der Admin vorbereitet hat (Postfächer, Signatur, gemeinsame Postfächer), geht auf die neue Person über */
    private function takeOver(\App\Entity\Invitation $inv, Member $m): void
    {
        foreach ($this->em->getRepository(\App\Entity\MailAccount::class)->findBy(['invitation' => $inv], ['id' => 'ASC']) as $pos => $a) {
            $a->assignTo($m);
            $a->setPosition($pos);
        }
        if ('' !== $inv->getSignature()) {
            $m->setSignature($inv->getSignature());
        }
        foreach ($inv->getSharedBoxes() as $boxId) {
            $box = $this->em->find(\App\Entity\MailAccount::class, $boxId);
            if (null !== $box && $box->isShared()) {
                $this->em->persist(new \App\Entity\SharedAccess($box, $m));
            }
        }
        $inv->setSharedBoxes([]);
        $this->em->flush();
    }
}
