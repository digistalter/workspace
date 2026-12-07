<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261203171812 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE invitations ADD signature LONGTEXT DEFAULT NULL, ADD shared_boxes JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE mail_accounts ADD invitation_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE mail_accounts ADD CONSTRAINT FK_171F5FE4A35D7AF0 FOREIGN KEY (invitation_id) REFERENCES invitations (id) ON DELETE CASCADE');
        $this->addSql('CREATE INDEX IDX_171F5FE4A35D7AF0 ON mail_accounts (invitation_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE invitations DROP signature, DROP shared_boxes');
        $this->addSql('ALTER TABLE mail_accounts DROP FOREIGN KEY FK_171F5FE4A35D7AF0');
        $this->addSql('DROP INDEX IDX_171F5FE4A35D7AF0 ON mail_accounts');
        $this->addSql('ALTER TABLE mail_accounts DROP invitation_id');
    }
}
