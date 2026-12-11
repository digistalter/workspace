<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Member;
use App\Entity\MemberSession;
use App\Install\InstallState;
use App\Security\Devices;
use Doctrine\ORM\EntityManagerInterface;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Führt die Liste der angemeldeten Geräte („Mein Zugang“), höchstens fünf je Person.
 * Wurde ein Gerät abgemeldet, ist auch seine Sitzung ungültig.
 */
final class SessionTrackerSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly Security $security,
        private readonly EntityManagerInterface $em,
        private readonly InstallState $state,
        private readonly Devices $devices,
        private readonly UrlGeneratorInterface $urls,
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
        $series = Devices::series($req->cookies->get('REMEMBERME'));
        if (null === $row) {
            if ($session->get('_ws_sid') === $id) {
                // Diese Sitzung war eingetragen und wurde abgemeldet
                $session->invalidate();
                $this->security->logout(false);

                return;
            }
            // Neue Sitzung (nach der Anmeldung oder nach einem Wechsel der Sitzungskennung).
            // Dasselbe Gerät ersetzt seinen alten Eintrag: gleiche Serie von „Angemeldet bleiben“,
            // die vorige Sitzung dieses Browsers oder gleicher Browser ohne laufende Sitzung.
            $old = $session->get('_ws_sid');
            foreach ($this->em->getRepository(MemberSession::class)->findBy(['member' => $user]) as $prev) {
                $idle = $prev->getLastSeen() < new \DateTimeImmutable('-'.MemberSession::IDLE.' seconds');
                if ($prev->getSessionId() === $old || (null !== $series && $prev->getRememberSeries() === $series)
                    || ($idle && $prev->getAgent() === mb_substr((string) $req->headers->get('User-Agent', ''), 0, 160))) {
                    $this->em->remove($prev);
                }
            }
            $this->em->flush();
            if ($this->devices->isFull($user)) {
                // Zu viele Geräte: erst eins abmelden
                if (str_starts_with($req->getPathInfo(), '/anmelden/geraete') || '/abmelden' === $req->getPathInfo()) {
                    return;
                }
                $event->setResponse(str_starts_with($req->getPathInfo(), '/api/')
                    ? new JsonResponse(['error' => 'Du bist auf zu vielen Geräten angemeldet.'], 409)
                    : new RedirectResponse($this->urls->generate('devices_full')));

                return;
            }
            $session->set('_ws_sid', $id);
            $row = new MemberSession($id, $user, (string) $req->headers->get('User-Agent', ''), $req->cookies->has('REMEMBERME'));
            if (null !== $series) {
                $row->setRememberSeries($series);
            }
            $this->em->persist($row);
            $user->touch();
            $this->em->flush();

            return;
        }
        if (null !== $series && $row->getRememberSeries() !== $series) {
            $row->setRememberSeries($series);
            $this->em->flush();
        }
        if ($row->getLastSeen() < new \DateTimeImmutable('-1 minute')) {
            $row->seen();
            $user->touch();
            $this->em->flush();
        }
    }
}
