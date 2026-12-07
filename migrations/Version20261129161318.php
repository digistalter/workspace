<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261129161318 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE mail_accounts (id INT AUTO_INCREMENT NOT NULL, kind VARCHAR(10) NOT NULL, name VARCHAR(60) NOT NULL, address VARCHAR(200) NOT NULL, display_name VARCHAR(100) NOT NULL, imap_host VARCHAR(200) NOT NULL, imap_port INT NOT NULL, imap_security VARCHAR(10) NOT NULL, smtp_host VARCHAR(200) NOT NULL, smtp_port INT NOT NULL, smtp_security VARCHAR(10) NOT NULL, login VARCHAR(200) NOT NULL, secret LONGTEXT NOT NULL, signature LONGTEXT DEFAULT \'\' NOT NULL, error VARCHAR(200) DEFAULT NULL, fail_count INT DEFAULT 0 NOT NULL, next_check DATETIME DEFAULT NULL, unread INT DEFAULT 0 NOT NULL, position INT DEFAULT 0 NOT NULL, owner_id INT DEFAULT NULL, setup_by_id INT DEFAULT NULL, INDEX IDX_171F5FE47E3C61F9 (owner_id), INDEX IDX_171F5FE4F03FA17 (setup_by_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE mail_outbox (id INT AUTO_INCREMENT NOT NULL, tries INT DEFAULT 0 NOT NULL, error VARCHAR(200) DEFAULT NULL, created_at DATETIME NOT NULL, payload LONGTEXT NOT NULL, account_id INT NOT NULL, sender_id INT DEFAULT NULL, INDEX IDX_B7DE6A1B9B6B5FBA (account_id), INDEX IDX_B7DE6A1BF624B39D (sender_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE mail_sent_by (id INT AUTO_INCREMENT NOT NULL, sent_at DATETIME NOT NULL, message_id VARCHAR(250) NOT NULL, account_id INT NOT NULL, member_id INT DEFAULT NULL, INDEX IDX_19C55D99537A1329 (message_id), INDEX IDX_19C55D999B6B5FBA (account_id), INDEX IDX_19C55D997597D3FE (member_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE mail_threads (id INT AUTO_INCREMENT NOT NULL, status VARCHAR(10) NOT NULL, heartbeat DATETIME DEFAULT NULL, draft_since DATETIME DEFAULT NULL, updated_at DATETIME NOT NULL, thread_key VARCHAR(200) NOT NULL, person_id INT DEFAULT NULL, locked_by_id INT DEFAULT NULL, account_id INT NOT NULL, UNIQUE INDEX UNIQ_B533BCB29B6B5FBA85CDFBBA (account_id, thread_key), INDEX IDX_B533BCB2217BBB47 (person_id), INDEX IDX_B533BCB27A88E00 (locked_by_id), INDEX IDX_B533BCB29B6B5FBA (account_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE shared_access (id INT AUTO_INCREMENT NOT NULL, account_id INT NOT NULL, member_id INT NOT NULL, UNIQUE INDEX UNIQ_659129609B6B5FBA7597D3FE (account_id, member_id), INDEX IDX_659129609B6B5FBA (account_id), INDEX IDX_659129607597D3FE (member_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE trusted_senders (id INT AUTO_INCREMENT NOT NULL, address VARCHAR(200) NOT NULL, member_id INT NOT NULL, UNIQUE INDEX UNIQ_DDA747CA7597D3FED4E6F81 (member_id, address), INDEX IDX_DDA747CA7597D3FE (member_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE mail_accounts ADD CONSTRAINT FK_171F5FE47E3C61F9 FOREIGN KEY (owner_id) REFERENCES members (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE mail_accounts ADD CONSTRAINT FK_171F5FE4F03FA17 FOREIGN KEY (setup_by_id) REFERENCES members (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE mail_outbox ADD CONSTRAINT FK_B7DE6A1B9B6B5FBA FOREIGN KEY (account_id) REFERENCES mail_accounts (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE mail_outbox ADD CONSTRAINT FK_B7DE6A1BF624B39D FOREIGN KEY (sender_id) REFERENCES members (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE mail_sent_by ADD CONSTRAINT FK_19C55D999B6B5FBA FOREIGN KEY (account_id) REFERENCES mail_accounts (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE mail_sent_by ADD CONSTRAINT FK_19C55D997597D3FE FOREIGN KEY (member_id) REFERENCES members (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE mail_threads ADD CONSTRAINT FK_B533BCB2217BBB47 FOREIGN KEY (person_id) REFERENCES members (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE mail_threads ADD CONSTRAINT FK_B533BCB27A88E00 FOREIGN KEY (locked_by_id) REFERENCES members (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE mail_threads ADD CONSTRAINT FK_B533BCB29B6B5FBA FOREIGN KEY (account_id) REFERENCES mail_accounts (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE shared_access ADD CONSTRAINT FK_659129609B6B5FBA FOREIGN KEY (account_id) REFERENCES mail_accounts (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE shared_access ADD CONSTRAINT FK_659129607597D3FE FOREIGN KEY (member_id) REFERENCES members (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE trusted_senders ADD CONSTRAINT FK_DDA747CA7597D3FE FOREIGN KEY (member_id) REFERENCES members (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE mail_accounts DROP FOREIGN KEY FK_171F5FE47E3C61F9');
        $this->addSql('ALTER TABLE mail_accounts DROP FOREIGN KEY FK_171F5FE4F03FA17');
        $this->addSql('ALTER TABLE mail_outbox DROP FOREIGN KEY FK_B7DE6A1B9B6B5FBA');
        $this->addSql('ALTER TABLE mail_outbox DROP FOREIGN KEY FK_B7DE6A1BF624B39D');
        $this->addSql('ALTER TABLE mail_sent_by DROP FOREIGN KEY FK_19C55D999B6B5FBA');
        $this->addSql('ALTER TABLE mail_sent_by DROP FOREIGN KEY FK_19C55D997597D3FE');
        $this->addSql('ALTER TABLE mail_threads DROP FOREIGN KEY FK_B533BCB2217BBB47');
        $this->addSql('ALTER TABLE mail_threads DROP FOREIGN KEY FK_B533BCB27A88E00');
        $this->addSql('ALTER TABLE mail_threads DROP FOREIGN KEY FK_B533BCB29B6B5FBA');
        $this->addSql('ALTER TABLE shared_access DROP FOREIGN KEY FK_659129609B6B5FBA');
        $this->addSql('ALTER TABLE shared_access DROP FOREIGN KEY FK_659129607597D3FE');
        $this->addSql('ALTER TABLE trusted_senders DROP FOREIGN KEY FK_DDA747CA7597D3FE');
        $this->addSql('DROP TABLE mail_accounts');
        $this->addSql('DROP TABLE mail_outbox');
        $this->addSql('DROP TABLE mail_sent_by');
        $this->addSql('DROP TABLE mail_threads');
        $this->addSql('DROP TABLE shared_access');
        $this->addSql('DROP TABLE trusted_senders');
    }
}
