<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Etappe 1: Personen, Einladungen, Workspace, Protokoll, Geräte, Sitzungen, „Angemeldet bleiben“. */
final class Version20261129000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Fundament';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE member_sessions (session_id VARCHAR(128) NOT NULL, agent VARCHAR(160) NOT NULL, remember TINYINT NOT NULL, created_at DATETIME NOT NULL, last_seen DATETIME NOT NULL, member_id INT NOT NULL, INDEX IDX_6DBD3EF97597D3FE (member_id), PRIMARY KEY (session_id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE workspace (id INT NOT NULL, name VARCHAR(80) NOT NULL, holiday_state VARCHAR(40) NOT NULL, retention_years INT DEFAULT 2 NOT NULL, last_cron_run DATETIME DEFAULT NULL, last_backup DATETIME DEFAULT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE members (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(80) NOT NULL, login VARCHAR(40) NOT NULL, color VARCHAR(7) NOT NULL, password VARCHAR(255) NOT NULL, role VARCHAR(10) NOT NULL, totp_secret LONGTEXT DEFAULT NULL, backup_codes JSON NOT NULL, vacation_days INT DEFAULT NULL, carry_over NUMERIC(5, 1) DEFAULT \'0.0\' NOT NULL, workdays JSON NOT NULL, homeoffice_days JSON NOT NULL, show_details TINYINT DEFAULT 1 NOT NULL, tour_seen TINYINT DEFAULT 0 NOT NULL, created_at DATETIME NOT NULL, last_active_at DATETIME DEFAULT NULL, UNIQUE INDEX UNIQ_45A0D2FFAA08CB10 (login), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE audit_log (id INT AUTO_INCREMENT NOT NULL, event VARCHAR(40) NOT NULL, detail VARCHAR(200) NOT NULL, ip VARCHAR(45) NOT NULL, agent VARCHAR(160) NOT NULL, created_at DATETIME NOT NULL, member_id INT DEFAULT NULL, INDEX IDX_F6E1C0F58B8E8428 (created_at), INDEX IDX_F6E1C0F57597D3FE (member_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE invitations (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(80) NOT NULL, color VARCHAR(7) NOT NULL, role VARCHAR(10) NOT NULL, token_hash VARCHAR(64) NOT NULL, expires_at DATETIME NOT NULL, reset_for_id INT DEFAULT NULL, UNIQUE INDEX UNIQ_232710AEB3BC57DA (token_hash), INDEX IDX_232710AEF9D367D4 (reset_for_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE rememberme_token (series VARCHAR(88) NOT NULL, value VARCHAR(88) NOT NULL, lastUsed DATETIME NOT NULL, class VARCHAR(100) DEFAULT \'\' NOT NULL, username VARCHAR(200) NOT NULL, PRIMARY KEY (series))');
        $this->addSql('ALTER TABLE member_sessions ADD CONSTRAINT FK_6DBD3EF97597D3FE FOREIGN KEY (member_id) REFERENCES members (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE audit_log ADD CONSTRAINT FK_F6E1C0F57597D3FE FOREIGN KEY (member_id) REFERENCES members (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE invitations ADD CONSTRAINT FK_232710AEF9D367D4 FOREIGN KEY (reset_for_id) REFERENCES members (id) ON DELETE CASCADE');
        $this->addSql('CREATE TABLE sessions (sess_id VARBINARY(128) NOT NULL PRIMARY KEY, sess_data LONGBLOB NOT NULL, sess_lifetime INTEGER UNSIGNED NOT NULL, sess_time INTEGER UNSIGNED NOT NULL, INDEX sess_lifetime_idx (sess_lifetime)) COLLATE utf8mb4_bin, ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('SET FOREIGN_KEY_CHECKS=0');
        $this->addSql('DROP TABLE IF EXISTS sessions');
        $this->addSql('DROP TABLE IF EXISTS rememberme_token');
        $this->addSql('DROP TABLE IF EXISTS member_sessions');
        $this->addSql('DROP TABLE IF EXISTS audit_log');
        $this->addSql('DROP TABLE IF EXISTS invitations');
        $this->addSql('DROP TABLE IF EXISTS workspace');
        $this->addSql('DROP TABLE IF EXISTS members');
        $this->addSql('SET FOREIGN_KEY_CHECKS=1');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
