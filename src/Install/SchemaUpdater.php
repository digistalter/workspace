<?php

declare(strict_types=1);

namespace App\Install;

use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\MigratorConfiguration;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Nach einem Update spielt der Cronjob neue Datenbankänderungen selbst ein (Webspace ohne Kommandozeile).
 */
final class SchemaUpdater
{
    public function __construct(
        #[Autowire(service: 'doctrine.migrations.dependency_factory')] private readonly DependencyFactory $df,
    ) {}

    /** @return int Anzahl eingespielter Änderungen */
    public function run(): int
    {
        $this->df->getMetadataStorage()->ensureInitialized();
        $new = $this->df->getMigrationStatusCalculator()->getNewMigrations();
        if (0 === \count($new)) {
            return 0;
        }
        $plan = $this->df->getMigrationPlanCalculator()->getPlanUntilVersion($this->df->getVersionAliasResolver()->resolveVersionAlias('latest'));
        $this->df->getMigrator()->migrate($plan, new MigratorConfiguration());

        return \count($new);
    }
}
