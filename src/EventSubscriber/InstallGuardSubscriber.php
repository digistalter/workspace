<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Install\InstallState;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/** Solange nicht eingerichtet ist, führt jede Seite zur Installation. */
final class InstallGuardSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly InstallState $state) {}

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', 40]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || $this->state->isInstalled()) {
            return;
        }
        $p = $event->getRequest()->getPathInfo();
        if (str_starts_with($p, '/install') || str_starts_with($p, '/cron') || str_starts_with($p, '/_') || str_starts_with($p, '/build')) {
            return;
        }
        $event->setResponse(new RedirectResponse('/install'));
    }
}
