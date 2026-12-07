<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvent;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvents;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

/**
 * Schutz gegen Durchprobieren des zweiten Faktors: nach 5 falschen Codes (App-Code, Notfallcode, Passkey)
 * innerhalb von 15 Minuten ist die Anmeldung beendet und für diese Person 15 Minuten gesperrt.
 */
final class TwoFactorGuardSubscriber implements EventSubscriberInterface
{
    private const LOCKED = '_ws_2fa_locked';

    public function __construct(
        #[Autowire(service: 'limiter.two_factor')] private readonly RateLimiterFactory $limiter,
        private readonly TokenStorageInterface $tokens,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            TwoFactorAuthenticationEvents::ATTEMPT => 'onAttempt',
            TwoFactorAuthenticationEvents::FAILURE => 'onFailure',
            TwoFactorAuthenticationEvents::COMPLETE => 'onComplete',
            KernelEvents::RESPONSE => ['onResponse', 0],
        ];
    }

    private function key(TwoFactorAuthenticationEvent $e): string
    {
        return mb_strtolower($e->getToken()->getUserIdentifier());
    }

    /** Gesperrt: gar nicht erst prüfen, auch ein richtiger Code hilft dann nicht */
    public function onAttempt(TwoFactorAuthenticationEvent $e): void
    {
        if (0 === $this->limiter->create($this->key($e))->consume(0)->getRemainingTokens()) {
            throw new CustomUserMessageAuthenticationException('Zu viele falsche Codes.');
        }
    }

    public function onFailure(TwoFactorAuthenticationEvent $e): void
    {
        $l = $this->limiter->create($this->key($e));
        $l->consume(1);
        if (0 === $l->consume(0)->getRemainingTokens()) {
            // Anmeldung beenden: wer es weiter versucht, muss erst wieder das Passwort eingeben (auch dort gebremst)
            $e->getRequest()->attributes->set(self::LOCKED, true);
        }
    }

    public function onComplete(TwoFactorAuthenticationEvent $e): void
    {
        $this->limiter->create($this->key($e))->reset();
    }

    public function onResponse(ResponseEvent $e): void
    {
        $r = $e->getRequest();
        if (!$r->attributes->get(self::LOCKED)) {
            return;
        }
        $this->tokens->setToken(null);
        if ($r->hasSession()) {
            $r->getSession()->invalidate();
        }
        $e->setResponse(new RedirectResponse('/anmelden?gesperrt=1'));
    }
}
