<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261130053901 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE event_guests (id INT AUTO_INCREMENT NOT NULL, status VARCHAR(10) NOT NULL, token_hash VARCHAR(64) NOT NULL, responded_at DATETIME DEFAULT NULL, email VARCHAR(200) NOT NULL, name VARCHAR(120) NOT NULL, event_id INT NOT NULL, INDEX IDX_7F88CBE0B3BC57DA (token_hash), UNIQUE INDEX UNIQ_7F88CBE071F7E88BE7927C74 (event_id, email), INDEX IDX_7F88CBE071F7E88B (event_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE event_guests ADD CONSTRAINT FK_7F88CBE071F7E88B FOREIGN KEY (event_id) REFERENCES events (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE events ADD ical_uid VARCHAR(120) DEFAULT \'\' NOT NULL, ADD ical_sequence INT DEFAULT 0 NOT NULL, ADD guest_account_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE events ADD CONSTRAINT FK_5387574AA6730F2B FOREIGN KEY (guest_account_id) REFERENCES mail_accounts (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_5387574AA6730F2B ON events (guest_account_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE event_guests DROP FOREIGN KEY FK_7F88CBE071F7E88B');
        $this->addSql('DROP TABLE event_guests');
        $this->addSql('ALTER TABLE events DROP FOREIGN KEY FK_5387574AA6730F2B');
        $this->addSql('DROP INDEX IDX_5387574AA6730F2B ON events');
        $this->addSql('ALTER TABLE events DROP ical_uid, DROP ical_sequence, DROP guest_account_id');
    }
}
