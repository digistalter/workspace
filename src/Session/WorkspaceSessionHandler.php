<?php

declare(strict_types=1);

namespace App\Session;

use App\Install\InstallState;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\NativeFileSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

/**
 * Sitzungen liegen in der Datenbank (nötig für „Überall abmelden“).
 * Vor der Installation gibt es noch keine Datenbank; dann werden Dateien genutzt.
 */
final class WorkspaceSessionHandler implements \SessionHandlerInterface
{
    private ?\SessionHandlerInterface $inner = null;

    public function __construct(private readonly InstallState $state, private readonly Connection $db)
    {
        // Dateisitzungen müssen vor dem Start der Sitzung eingerichtet werden
        if (!$state->isInstalled()) {
            $this->inner = new NativeFileSessionHandler($state->projectDir().'/var/sessions');
        }
    }

    private function inner(): \SessionHandlerInterface
    {
        if (null === $this->inner) {
            $pdo = $this->db->getNativeConnection();
            $this->inner = new PdoSessionHandler($pdo instanceof \PDO ? $pdo : throw new \RuntimeException('PDO erwartet'), ['db_table' => 'sessions', 'lock_mode' => PdoSessionHandler::LOCK_ADVISORY]);
        }

        return $this->inner;
    }

    public function open(string $path, string $name): bool { return $this->inner()->open($path, $name); }
    public function close(): bool { return $this->inner()->close(); }
    public function read(string $id): string|false { return $this->inner()->read($id); }
    public function write(string $id, string $data): bool { return $this->inner()->write($id, $data); }
    public function destroy(string $id): bool { return $this->inner()->destroy($id); }
    public function gc(int $max_lifetime): int|false { return $this->inner()->gc($max_lifetime); }
}
