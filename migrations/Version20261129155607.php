<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261129155607 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE event_attendees (id INT AUTO_INCREMENT NOT NULL, status VARCHAR(6) NOT NULL, seen TINYINT NOT NULL, dismissed TINYINT DEFAULT 0 NOT NULL, event_id INT NOT NULL, member_id INT NOT NULL, UNIQUE INDEX UNIQ_4E5C551871F7E88B7597D3FE (event_id, member_id), INDEX IDX_4E5C551871F7E88B (event_id), INDEX IDX_4E5C55187597D3FE (member_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE events (id INT AUTO_INCREMENT NOT NULL, kind VARCHAR(10) NOT NULL, title VARCHAR(200) NOT NULL, starts_at DATETIME NOT NULL, ends_at DATETIME NOT NULL, all_day TINYINT NOT NULL, recurrence VARCHAR(10) DEFAULT \'\' NOT NULL, repeat_until DATE DEFAULT NULL, exdates JSON NOT NULL, location VARCHAR(200) DEFAULT \'\' NOT NULL, note LONGTEXT DEFAULT \'\' NOT NULL, private TINYINT DEFAULT 0 NOT NULL, reminder INT DEFAULT NULL, travel INT DEFAULT 0 NOT NULL, buffer INT DEFAULT 0 NOT NULL, tasks JSON NOT NULL, vacation_days JSON DEFAULT NULL, half_start TINYINT DEFAULT 0 NOT NULL, half_end TINYINT DEFAULT 0 NOT NULL, cancelled_at DATETIME DEFAULT NULL, change_note VARCHAR(60) DEFAULT NULL, updated_at DATETIME NOT NULL, owner_id INT NOT NULL, INDEX IDX_5387574A55A0507C (starts_at), INDEX IDX_5387574A2F4A8AA7 (ends_at), INDEX IDX_5387574A7E3C61F9 (owner_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE workplace (id INT AUTO_INCREMENT NOT NULL, day DATE NOT NULL, place VARCHAR(6) NOT NULL, member_id INT NOT NULL, UNIQUE INDEX UNIQ_D0FB92EE7597D3FEE5A02990 (member_id, day), INDEX IDX_D0FB92EE7597D3FE (member_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE event_attendees ADD CONSTRAINT FK_4E5C551871F7E88B FOREIGN KEY (event_id) REFERENCES events (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE event_attendees ADD CONSTRAINT FK_4E5C55187597D3FE FOREIGN KEY (member_id) REFERENCES members (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE events ADD CONSTRAINT FK_5387574A7E3C61F9 FOREIGN KEY (owner_id) REFERENCES members (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE workplace ADD CONSTRAINT FK_D0FB92EE7597D3FE FOREIGN KEY (member_id) REFERENCES members (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE event_attendees DROP FOREIGN KEY FK_4E5C551871F7E88B');
        $this->addSql('ALTER TABLE event_attendees DROP FOREIGN KEY FK_4E5C55187597D3FE');
        $this->addSql('ALTER TABLE events DROP FOREIGN KEY FK_5387574A7E3C61F9');
        $this->addSql('ALTER TABLE workplace DROP FOREIGN KEY FK_D0FB92EE7597D3FE');
        $this->addSql('DROP TABLE event_attendees');
        $this->addSql('DROP TABLE events');
        $this->addSql('DROP TABLE workplace');
    }
}
