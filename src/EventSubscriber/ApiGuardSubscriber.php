<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Schutz gegen gefälschte Anfragen für die Schnittstelle der Oberfläche:
 * Ändernde Anfragen brauchen eine eigene Kopfzeile, die fremde Seiten nicht setzen können (dazu SameSite=Strict).
 */
final class ApiGuardSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', 30]];
    }

    public function onRequest(RequestEvent $e): void
    {
        $r = $e->getRequest();
        if (!str_starts_with($r->getPathInfo(), '/api/') || \in_array($r->getMethod(), ['GET', 'HEAD'], true)) {
            return;
        }
        if ('1' !== $r->headers->get('X-Workspace')) {
            $e->setResponse(new JsonResponse(['error' => 'Anfrage abgelehnt.'], 403));
        }
    }
}
