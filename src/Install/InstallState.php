<?php

declare(strict_types=1);

namespace App\Install;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Wo der Workspace seine Dateien außerhalb der Datenbank ablegt und ob er eingerichtet ist. */
final class InstallState
{
    private readonly string $var;

    public function __construct(
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
        #[Autowire('%kernel.environment%')] private readonly string $env = 'prod',
    ) {
        // Tests nutzen eigene Dateien, damit sie die Entwicklungs-Installation nicht berühren
        $this->var = $projectDir.'/var'.('test' === $env ? '/test' : '');
    }

    public function isInstalled(): bool { return is_file($this->lockFile()); }
    public function lockFile(): string { return $this->var.'/installed.lock'; }
    public function codeFile(): string { return 'test' === $this->env ? $this->var.'/installationscode.txt' : $this->projectDir.'/installationscode.txt'; }
    public function envFile(): string { return $this->projectDir.'/.env.local'; }
    public function keyDir(): string { return $this->var.'/keys'; }
    public function backupDir(): string { return $this->var.'/backups'; }
    public function avatarDir(): string { return $this->var.'/avatars'; }
    public function noteImageDir(): string { return $this->var.'/note-images'; }
    public function projectDir(): string { return $this->projectDir; }

    /** Geheimer Teil der Cron-Adresse; wird bei der Installation erzeugt. */
    public function cronSecret(): string
    {
        $f = $this->keyDir().'/cron.secret';
        if (!is_file($f)) {
            if (!is_dir($this->keyDir())) {
                mkdir($this->keyDir(), 0700, true);
            }
            file_put_contents($f, bin2hex(random_bytes(16)));
            chmod($f, 0600);
        }

        return trim((string) file_get_contents($f));
    }

    public function markInstalled(): void
    {
        file_put_contents($this->lockFile(), date(DATE_ATOM));
        if (is_file($this->codeFile())) {
            unlink($this->codeFile());
        }
    }
}
