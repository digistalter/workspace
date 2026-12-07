<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Member;
use App\Service\Agent;
use App\Service\Audit;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvent;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;

/** Protokolliert Anmeldungen (erst nach dem zweiten Faktor) und Fehlversuche. */
final class LoginSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly Audit $audit) {}

    public static function getSubscribedEvents(): array
    {
        return [
            TwoFactorAuthenticationEvents::COMPLETE => 'onComplete',
            TwoFactorAuthenticationEvents::FAILURE => 'onCodeFailure',
            LoginFailureEvent::class => 'onFailure',
        ];
    }

    public function onComplete(TwoFactorAuthenticationEvent $e): void
    {
        $u = $e->getToken()->getUser();
        if ($u instanceof Member) {
            $this->audit->log($u, 'login', Agent::label((string) $e->getRequest()->headers->get('User-Agent')));
        }
    }

    public function onCodeFailure(TwoFactorAuthenticationEvent $e): void
    {
        $u = $e->getToken()->getUser();
        $this->audit->log($u instanceof Member ? $u : null, 'login_code_failed', '');
    }

    public function onFailure(LoginFailureEvent $e): void
    {
        // Falsche Codes beim zweiten Faktor protokolliert onCodeFailure
        if ($e->getAuthenticator() instanceof \Scheb\TwoFactorBundle\Security\Http\Authenticator\TwoFactorAuthenticator) {
            return;
        }
        $this->audit->log(null, 'login_failed', (string) $e->getRequest()->request->get('login', ''));
    }
}
