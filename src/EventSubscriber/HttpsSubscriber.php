<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Im Betrieb nur über HTTPS: Aufrufe über http:// werden dauerhaft umgeleitet (HSTS setzt SecurityHeadersSubscriber).
 * Hinter einem Proxy des Anbieters muss TRUSTED_PROXIES gesetzt sein, sonst erkennt PHP HTTPS nicht.
 * Abschalten nur für besondere Umgebungen mit WORKSPACE_FORCE_HTTPS=0.
 */
final class HttpsSubscriber implements EventSubscriberInterface
{
    public function __construct(
        #[Autowire('%kernel.environment%')] private readonly string $env,
        #[Autowire('%env(bool:default:force_https_default:WORKSPACE_FORCE_HTTPS)%')] private readonly bool $force = true,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', 300]];
    }

    public function onRequest(RequestEvent $e): void
    {
        $r = $e->getRequest();
        if (!$e->isMainRequest() || 'prod' !== $this->env || !$this->force || $r->isSecure()) {
            return;
        }
        $host = $r->getHost();
        if (\in_array($host, ['localhost', '127.0.0.1', '::1'], true) || str_ends_with($host, '.localhost')) {
            return;
        }
        // Hinter einem Proxy ohne TRUSTED_PROXIES nicht endlos umleiten
        if ('https' === strtolower((string) $r->headers->get('X-Forwarded-Proto')) || 'on' === strtolower((string) $r->headers->get('X-Forwarded-Ssl'))) {
            return;
        }
        $e->setResponse(new RedirectResponse('https://'.$r->getHttpHost().$r->getRequestUri(), 301));
    }
}
