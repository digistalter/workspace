<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\AppIcon;
use App\Twig\WorkspaceExtension;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Als App installieren: das Manifest und die Symbole in der Farbe des Workspace. Ohne Anmeldung abrufbar, weil Browser und
 * Betriebssystem es ohne Sitzung laden.
 */
final class WebAppController extends AbstractController
{
    public function __construct(
        private readonly WorkspaceExtension $ws,
        #[\Symfony\Component\DependencyInjection\Attribute\Autowire('%kernel.cache_dir%')] private readonly string $cacheDir,
    ) {}

    /** App-Symbol als PNG in der Farbe des Workspace; einmal berechnet, dann aus dem Zwischenspeicher */
    #[Route('/app-symbol/{kind}-{size}.png', requirements: ['kind' => 'any|maskable|apple', 'size' => '180|192|512'], methods: ['GET'])]
    public function icon(string $kind, int $size): Response
    {
        $accent = $this->ws->accent();
        $file = $this->cacheDir.'/app-icon/'.AppIcon::VERSION.'-'.ltrim($accent, '#').'-'.$kind.'-'.$size.'.png';
        if (!is_file($file)) {
            @mkdir(\dirname($file), 0o775, true);
            file_put_contents($file, AppIcon::render($kind, $size, $accent));
        }
        $r = new BinaryFileResponse($file, 200, ['Content-Type' => 'image/png']);
        $r->setPublic();
        $r->setMaxAge(31536000);

        return $r;
    }

    #[Route('/manifest.webmanifest', methods: ['GET'])]
    public function manifest(): Response
    {
        $name = $this->ws->name();
        $icons = [];
        foreach ([192, 512] as $size) {
            $icons[] = ['src' => $this->ws->icon('any', $size), 'sizes' => $size.'x'.$size, 'type' => 'image/png', 'purpose' => 'any'];
            $icons[] = ['src' => $this->ws->icon('maskable', $size), 'sizes' => $size.'x'.$size, 'type' => 'image/png', 'purpose' => 'maskable'];
        }
        $short = static fn (string $n, string $url) => ['name' => $n, 'url' => $url, 'icons' => [['src' => $icons[0]['src'], 'sizes' => '192x192', 'type' => 'image/png']]];
        $r = new JsonResponse([
            'id' => '/', 'name' => $name, 'short_name' => mb_substr($name, 0, 12), 'description' => 'E-Mail, Kalender, Kontakte und Notizen für dein Team',
            'lang' => 'de', 'dir' => 'ltr', 'start_url' => '/', 'scope' => '/',
            'display' => 'standalone', 'display_override' => ['window-controls-overlay', 'standalone', 'minimal-ui'], 'orientation' => 'any',
            'background_color' => '#ffffff', 'theme_color' => '#ffffff',
            'categories' => ['productivity', 'business'],
            'launch_handler' => ['client_mode' => 'navigate-existing'],
            'icons' => $icons,
            'shortcuts' => [$short('Kalender', '/kalender'), $short('Aufgaben', '/aufgaben'), $short('E-Mail', '/mail'), $short('Kontakte', '/kontakte'), $short('Notizen', '/notizen')],
        ], 200, ['Content-Type' => 'application/manifest+json']);
        $r->setPublic();
        $r->setMaxAge(300);

        return $r;
    }
}
