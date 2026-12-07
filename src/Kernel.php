<?php

declare(strict_types=1);

namespace App;

use App\Security\Crypto;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function boot(): void
    {
        parent::boot();
        // Alles gilt in deutscher Zeit, Sommerzeit automatisch
        date_default_timezone_set('Europe/Berlin');
        // Schlüssel für Geheimnisse liegt außerhalb der Datenbank und außerhalb von public/
        Crypto::configure($this->getProjectDir().'/var'.('test' === $this->environment ? '/test' : '').'/keys/app.key');
    }

    /** Version aus dem Upload-Paket (Datei VERSION), leer in der Entwicklung */
    public function version(): string
    {
        $f = $this->getProjectDir().'/VERSION';

        return is_file($f) ? (string) preg_replace('/[^a-z0-9.-]/i', '', (string) file_get_contents($f)) : '';
    }

    /** Jede Version bekommt einen eigenen Zwischenspeicher: nach einem Update muss niemand var/cache löschen */
    public function getCacheDir(): string
    {
        $v = $this->version();

        return parent::getCacheDir().('' !== $v ? '-'.$v : '');
    }
}
