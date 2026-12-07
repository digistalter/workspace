<?php

declare(strict_types=1);

namespace App\Twig;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** Bindet die vorab gebauten Dateien aus public/build ein (Vite-Manifest). */
final class ViteExtension extends AbstractExtension
{
    /** @var array<string, array{file: string, css?: list<string>, imports?: list<string>}>|null */
    private ?array $manifest = null;

    public function __construct(#[Autowire('%kernel.project_dir%/public/build/.vite/manifest.json')] private readonly string $manifestFile) {}

    public function getFunctions(): array
    {
        return [new TwigFunction('vite_tags', $this->tags(...), ['is_safe' => ['html']])];
    }

    public function tags(string $entry): string
    {
        $m = $this->manifest ??= is_file($this->manifestFile) ? json_decode((string) file_get_contents($this->manifestFile), true, flags: JSON_THROW_ON_ERROR) : [];
        $key = 'app' === $entry ? 'assets/app/main.ts' : 'assets/'.$entry.'.ts';
        if (!isset($m[$key])) {
            return '<!-- Oberfläche noch nicht gebaut: npm run build -->';
        }
        // CSS des Einstiegs und aller eingebundenen Teile, jeweils nur einmal
        $css = [];
        $walk = function (string $k) use (&$walk, &$css, $m): void {
            foreach ($m[$k]['css'] ?? [] as $c) {
                $css[$c] = true;
            }
            foreach ($m[$k]['imports'] ?? [] as $i) {
                $walk($i);
            }
        };
        $walk($key);
        $out = '';
        foreach (array_keys($css) as $c) {
            $out .= '<link rel="stylesheet" href="/build/'.$c.'">';
        }

        return $out.'<script type="module" src="/build/'.$m[$key]['file'].'"></script>';
    }
}
