<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206200712 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'E-Mail-Regeln je Postfach';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE mail_rules (id INT AUTO_INCREMENT NOT NULL, conditions JSON NOT NULL, target VARCHAR(300) NOT NULL, mark_read TINYINT DEFAULT 0 NOT NULL, enabled TINYINT DEFAULT 1 NOT NULL, position INT DEFAULT 0 NOT NULL, hits INT DEFAULT 0 NOT NULL, last_hit DATETIME DEFAULT NULL, account_id INT NOT NULL, INDEX IDX_BD593B539B6B5FBA (account_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE mail_rules ADD CONSTRAINT FK_BD593B539B6B5FBA FOREIGN KEY (account_id) REFERENCES mail_accounts (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE mail_accounts ADD rules_uid INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mail_rules DROP FOREIGN KEY FK_BD593B539B6B5FBA');
        $this->addSql('DROP TABLE mail_rules');
        $this->addSql('ALTER TABLE mail_accounts DROP rules_uid');
    }
}
