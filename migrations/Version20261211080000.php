<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261211080000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Single oder Team; Geschichte von Homeoffice und Büro ab dem Update';
    }

    public function up(Schema $schema): void
    {
        // Bestehende Workspaces bleiben Team. Die Geschichte beginnt heute, rückwirkend wird nichts erfunden.
        $this->addSql("ALTER TABLE workspace ADD mode VARCHAR(6) DEFAULT 'team' NOT NULL, ADD presence_since DATE DEFAULT NULL, ADD presence_fixed DATE DEFAULT NULL");
        $this->addSql('UPDATE workspace SET presence_since = CURDATE(), presence_fixed = CURDATE() - INTERVAL 1 DAY');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE workspace DROP mode, DROP presence_since, DROP presence_fixed');
    }
}
