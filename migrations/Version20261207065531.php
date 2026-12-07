<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261207065531 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Der Workspace heißt immer „Workspace“: eigener Name entfällt';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE workspace DROP name');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE workspace ADD name VARCHAR(80) DEFAULT \'Workspace\' NOT NULL');
    }
}
