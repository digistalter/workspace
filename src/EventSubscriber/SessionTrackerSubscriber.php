<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Member;
use App\Entity\MemberSession;
use App\Install\InstallState;
use Doctrine\ORM\EntityManagerInterface;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Führt die Liste der angemeldeten Geräte („Mein Zugang“).
 * Wurde ein Gerät abgemeldet, ist auch seine Sitzung ungültig.
 */
final class SessionTrackerSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly Security $security,
        private readonly EntityManagerInterface $em,
        private readonly InstallState $state,
    ) {}

    public static function getSubscribedEvents(): array
    {
        // nach der Firewall (Priorität 8)
        return [KernelEvents::REQUEST => ['onRequest', 0]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || !$this->state->isInstalled()) {
            return;
        }
        $token = $this->security->getToken();
        $user = $token?->getUser();
        if (!$user instanceof Member || $token instanceof TwoFactorTokenInterface) {
            return;
        }
        $req = $event->getRequest();
        if (!$req->hasSession() || !$req->getSession()->isStarted() && !$req->cookies->has($req->getSession()->getName())) {
            return;
        }
        $session = $req->getSession();
        $id = $session->getId();
        if ('' === $id) {
            return;
        }
        $row = $this->em->find(MemberSession::class, $id);
        if (null === $row) {
            if ($session->get('_ws_sid') === $id) {
                // Diese Sitzung war eingetragen und wurde abgemeldet („Überall abmelden“)
                $session->invalidate();
                $this->security->logout(false);

                return;
            }
            // Neue Sitzung (nach der Anmeldung oder nach einem Wechsel der Sitzungskennung)
            $old = $session->get('_ws_sid');
            if (\is_string($old) && null !== ($prev = $this->em->find(MemberSession::class, $old))) {
                $this->em->remove($prev);
            }
            $session->set('_ws_sid', $id);
            $this->em->persist(new MemberSession($id, $user, (string) $req->headers->get('User-Agent', ''), $req->cookies->has('REMEMBERME')));
            $user->touch();
            $this->em->flush();

            return;
        }
        if ($row->getLastSeen() < new \DateTimeImmutable('-1 minute')) {
            $row->seen();
            $user->touch();
            $this->em->flush();
        }
    }
}
