<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261129202641 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE passkeys (id INT AUTO_INCREMENT NOT NULL, created_at DATETIME NOT NULL, last_used_at DATETIME DEFAULT NULL, credential_id VARCHAR(255) NOT NULL, record LONGTEXT NOT NULL, name VARCHAR(60) NOT NULL, member_id INT NOT NULL, UNIQUE INDEX UNIQ_42BD77282558A7A5 (credential_id), INDEX IDX_42BD77287597D3FE (member_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE passkeys ADD CONSTRAINT FK_42BD77287597D3FE FOREIGN KEY (member_id) REFERENCES members (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE passkeys DROP FOREIGN KEY FK_42BD77287597D3FE');
        $this->addSql('DROP TABLE passkeys');
    }
}
