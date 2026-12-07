<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Install\InstallState;
use App\Install\SchemaUpdater;
use App\Kernel;
use Doctrine\DBAL\Connection;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Nach einem Update gleicht der erste Aufruf die Datenbank an, noch bevor Anmeldung oder Seiten darauf zugreifen.
 * Ein Merker pro Version (var/schema/<Version>) sorgt dafür, dass das nur einmal passiert.
 */
final class SchemaSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly KernelInterface $kernel,
        private readonly InstallState $state,
        private readonly SchemaUpdater $schema,
        private readonly Connection $db,
    ) {}

    public static function getSubscribedEvents(): array
    {
        // Vor Sitzung und Firewall
        return [KernelEvents::REQUEST => ['onRequest', 1024]];
    }

    public function onRequest(RequestEvent $e): void
    {
        $version = $this->kernel instanceof Kernel ? $this->kernel->version() : '';
        if (!$e->isMainRequest() || '' === $version || !$this->state->isInstalled()) {
            return;
        }
        $marker = $this->state->projectDir().'/var/schema/'.$version;
        if (is_file($marker)) {
            return;
        }
        // Nur ein Aufruf arbeitet, die anderen warten kurz
        if (1 !== (int) $this->db->fetchOne("SELECT GET_LOCK('workspace_schema', 30)")) {
            return;
        }
        try {
            if (!is_file($marker)) {
                $this->schema->run();
                @mkdir(\dirname($marker), 0o770, true);
                @file_put_contents($marker, date(DATE_ATOM));
            }
        } finally {
            $this->db->fetchOne("SELECT RELEASE_LOCK('workspace_schema')");
        }
    }
}
