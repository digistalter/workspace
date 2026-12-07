<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Schutz vor Verbindungen ins interne Netz (SSRF): Kalender-Abos und Mail-Server dürfen nur öffentliche Adressen nutzen.
 * Für einen vServer mit eigenem Mailserver lässt sich das für Mail mit WORKSPACE_ALLOW_INTERNAL_MAIL=1 erlauben.
 */
final class NetGuard
{
    public function __construct(
        #[Autowire('%env(bool:default::WORKSPACE_ALLOW_INTERNAL_MAIL)%')] private readonly ?bool $allowInternalMail = false,
        #[Autowire('%kernel.environment%')] private readonly string $env = 'prod',
    ) {}

    /** Öffentliche IP des Hosts oder eine Ausnahme mit verständlicher Meldung */
    public static function publicIp(string $host): string
    {
        $host = trim($host, '[] ');
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        if (!$ips) {
            throw new \RuntimeException('Den Server „'.$host.'“ gibt es nicht.');
        }
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new \RuntimeException('Der Server „'.$host.'“ liegt im internen Netz und ist nicht erlaubt.');
            }
        }

        return $ips[0];
    }

    /** Mail-Server prüfen; das Beispielpostfach „demo“ gibt es nur in der Entwicklung */
    public function checkMailHost(string $host): void
    {
        if ('demo' === $host && 'prod' !== $this->env) {
            return;
        }
        if ('' === trim($host)) {
            throw new \RuntimeException('Bitte gib einen Server an.');
        }
        if ($this->allowInternalMail) {
            return;
        }
        self::publicIp($host);
    }
}
