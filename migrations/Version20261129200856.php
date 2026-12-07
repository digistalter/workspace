<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261129200856 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE contacts (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(120) NOT NULL, phone VARCHAR(40) DEFAULT \'\' NOT NULL, birthday VARCHAR(11) DEFAULT \'\' NOT NULL, note LONGTEXT NOT NULL, auto TINYINT DEFAULT 0 NOT NULL, deleted TINYINT DEFAULT 0 NOT NULL, source VARCHAR(60) DEFAULT \'\' NOT NULL, updated_at DATETIME NOT NULL, bday_show JSON NOT NULL, address VARCHAR(200) NOT NULL, updated_by_id INT DEFAULT NULL, owner_id INT DEFAULT NULL, INDEX IDX_33401573D4E6F81 (address), INDEX IDX_33401573896DBBDE (updated_by_id), INDEX IDX_334015737E3C61F9 (owner_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE contacts ADD CONSTRAINT FK_33401573896DBBDE FOREIGN KEY (updated_by_id) REFERENCES members (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE contacts ADD CONSTRAINT FK_334015737E3C61F9 FOREIGN KEY (owner_id) REFERENCES members (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE contacts DROP FOREIGN KEY FK_33401573896DBBDE');
        $this->addSql('ALTER TABLE contacts DROP FOREIGN KEY FK_334015737E3C61F9');
        $this->addSql('DROP TABLE contacts');
    }
}
