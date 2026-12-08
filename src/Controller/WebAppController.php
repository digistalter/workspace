<?php

declare(strict_types=1);

namespace App\Controller;

use App\Twig\WorkspaceExtension;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Als App installieren: das Manifest (Symbole liegen fertig in public/app-icon). Ohne Anmeldung abrufbar, weil Browser und
 * Betriebssystem es ohne Sitzung laden.
 */
final class WebAppController extends AbstractController
{
    public function __construct(private readonly WorkspaceExtension $ws) {}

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
            'background_color' => '#f4f3f1', 'theme_color' => '#f4f3f1',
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
