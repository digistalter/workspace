<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261129201329 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE mail_threads ADD taken_from_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE mail_threads ADD CONSTRAINT FK_B533BCB27FF01396 FOREIGN KEY (taken_from_id) REFERENCES members (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_B533BCB27FF01396 ON mail_threads (taken_from_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE mail_threads DROP FOREIGN KEY FK_B533BCB27FF01396');
        $this->addSql('DROP INDEX IDX_B533BCB27FF01396 ON mail_threads');
        $this->addSql('ALTER TABLE mail_threads DROP taken_from_id');
    }
}
