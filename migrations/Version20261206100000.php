<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Termine: Als frei anzeigen';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE events ADD show_free TINYINT(1) DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE events DROP show_free');
    }
}
