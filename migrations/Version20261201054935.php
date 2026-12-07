<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261201054935 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE note_shares (id INT AUTO_INCREMENT NOT NULL, note_id INT NOT NULL, member_id INT NOT NULL, UNIQUE INDEX UNIQ_888D26A826ED08557597D3FE (note_id, member_id), INDEX IDX_888D26A826ED0855 (note_id), INDEX IDX_888D26A87597D3FE (member_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE notes (id INT AUTO_INCREMENT NOT NULL, title VARCHAR(200) DEFAULT \'\' NOT NULL, body LONGTEXT NOT NULL, shared_all TINYINT DEFAULT 0 NOT NULL, version INT DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, editing_at DATETIME DEFAULT NULL, updated_by_id INT DEFAULT NULL, editing_by_id INT DEFAULT NULL, owner_id INT NOT NULL, INDEX IDX_11BA68C896DBBDE (updated_by_id), INDEX IDX_11BA68C96A6FC1 (editing_by_id), INDEX IDX_11BA68C7E3C61F9 (owner_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE note_shares ADD CONSTRAINT FK_888D26A826ED0855 FOREIGN KEY (note_id) REFERENCES notes (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE note_shares ADD CONSTRAINT FK_888D26A87597D3FE FOREIGN KEY (member_id) REFERENCES members (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE notes ADD CONSTRAINT FK_11BA68C896DBBDE FOREIGN KEY (updated_by_id) REFERENCES members (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE notes ADD CONSTRAINT FK_11BA68C96A6FC1 FOREIGN KEY (editing_by_id) REFERENCES members (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE notes ADD CONSTRAINT FK_11BA68C7E3C61F9 FOREIGN KEY (owner_id) REFERENCES members (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE note_shares DROP FOREIGN KEY FK_888D26A826ED0855');
        $this->addSql('ALTER TABLE note_shares DROP FOREIGN KEY FK_888D26A87597D3FE');
        $this->addSql('ALTER TABLE notes DROP FOREIGN KEY FK_11BA68C896DBBDE');
        $this->addSql('ALTER TABLE notes DROP FOREIGN KEY FK_11BA68C96A6FC1');
        $this->addSql('ALTER TABLE notes DROP FOREIGN KEY FK_11BA68C7E3C61F9');
        $this->addSql('DROP TABLE note_shares');
        $this->addSql('DROP TABLE notes');
    }
}
