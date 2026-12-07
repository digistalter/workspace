<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206152103 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Kontakte: Vorname, Nachname, Firma';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE contacts ADD first_name VARCHAR(80) DEFAULT \'\' NOT NULL, ADD last_name VARCHAR(80) DEFAULT \'\' NOT NULL, ADD company VARCHAR(120) DEFAULT \'\' NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE contacts DROP first_name, DROP last_name, DROP company');
    }
}
