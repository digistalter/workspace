<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Member;
use App\Entity\MemberSession;
use App\Security\Devices;
use App\Service\Agent;
use Doctrine\ORM\EntityManagerInterface;
use App\Security\Passkey\PasskeyService;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

final class SecurityController extends AbstractController
{
    #[Route('/anmelden', name: 'app_login')]
    public function login(AuthenticationUtils $utils, Request $req): Response
    {
        if ($this->getUser()) {
            return $this->redirectToRoute('app_home');
        }
        $error = $utils->getLastAuthenticationError();

        return $this->render('auth/login.html.twig', [
            'last_username' => $utils->getLastUsername(),
            'error' => $error,
            'throttled' => $error instanceof TooManyLoginAttemptsAuthenticationException,
            'locked' => $req->query->has('gesperrt'),
        ]);
    }

    /** Passkey beim Bestätigen: Optionen für den Browser (nur während der Zwei-Faktor-Anmeldung) */
    #[Route('/anmelden/passkey', name: 'passkey_login_options', methods: ['GET'])]
    public function passkeyOptions(Request $r, TokenStorageInterface $tokens, PasskeyService $passkeys): Response
    {
        $t = $tokens->getToken();
        $m = $t instanceof TwoFactorTokenInterface ? $t->getUser() : null;
        if (!$m instanceof Member || [] === $m->getPasskeys()) {
            return new JsonResponse(['error' => 'Kein Passkey'], 403);
        }

        return new JsonResponse($passkeys->requestOptions($m, $r), json: true);
    }

    /** Auf zu vielen Geräten angemeldet: erst ein anderes abmelden, dann geht es hier weiter */
    #[Route('/anmelden/geraete', name: 'devices_full', methods: ['GET', 'POST'])]
    public function devicesFull(Request $req, Devices $devices, EntityManagerInterface $em): Response
    {
        $me = $this->getUser();
        if (!$me instanceof Member) {
            return $this->redirectToRoute('app_login');
        }
        $list = $devices->of($me);
        if ($req->isMethod('POST') && $this->isCsrfTokenValid('devices', (string) $req->request->get('_token'))) {
            foreach ($list as $s) {
                if (Devices::key($s) === $req->request->get('device')) {
                    $devices->end($s);
                }
            }
            $em->flush();

            return $this->redirectToRoute('app_home');
        }
        if (\count($list) < MemberSession::MAX) {
            return $this->redirectToRoute('app_home');
        }

        return $this->render('auth/devices.html.twig', ['max' => MemberSession::MAX, 'devices' => array_map(static fn (MemberSession $s) => [
            'key' => Devices::key($s), 'label' => Agent::label($s->getAgent()), 'lastSeen' => $s->getLastSeen(),
        ], $list)]);
    }

    #[Route('/abmelden', name: 'app_logout')]
    public function logout(): never
    {
        throw new \LogicException('Wird von der Firewall erledigt.');
    }
}
