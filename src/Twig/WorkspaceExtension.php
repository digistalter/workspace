<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\WorkspaceSettings;
use App\Install\InstallState;
use App\Service\AppIcon;
use App\Service\Theme;
use Doctrine\ORM\EntityManagerInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** Name des Workspace für Seiten ohne Vue (Anmelden, Bestätigen, Einladung) */
final class WorkspaceExtension extends AbstractExtension
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly InstallState $state) {}

    public function getFunctions(): array
    {
        return [
            new TwigFunction('workspace_name', $this->name(...)),
            new TwigFunction('workspace_theme', $this->theme(...), ['is_safe' => ['html']]),
            new TwigFunction('workspace_favicon', $this->favicon(...)),
            new TwigFunction('workspace_icon', $this->icon(...)),
        ];
    }

    public function accent(): string
    {
        if (!$this->state->isInstalled()) {
            return Theme::DEFAULT;
        }
        try {
            return $this->em->find(WorkspaceSettings::class, 1)?->getAccent() ?? Theme::DEFAULT;
        } catch (\Throwable) {
            return Theme::DEFAULT;
        }
    }

    /** Farbe des Workspace als Stil-Block (nach den übrigen Stilen einbinden) */
    public function theme(): string
    {
        return '<style id="ws-theme">'.Theme::css($this->accent()).'</style>';
    }

    public function favicon(): string
    {
        return AppIcon::favicon($this->accent());
    }

    /** Adresse eines App-Symbols */
    public function icon(string $kind = 'any', int $size = 192): string
    {
        return AppIcon::png($kind, $size, $this->accent());
    }

    public function name(): string
    {
        if (!$this->state->isInstalled()) {
            return 'Workspace';
        }
        try {
            return $this->em->find(WorkspaceSettings::class, 1)?->getName() ?: 'Workspace';
        } catch (\Throwable) {
            return 'Workspace';
        }
    }
}
