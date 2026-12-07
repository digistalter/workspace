<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206211555 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Terminlinks und Arbeitszeit je Person';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE booking_links (id INT AUTO_INCREMENT NOT NULL, token VARCHAR(32) NOT NULL, title VARCHAR(120) NOT NULL, kind VARCHAR(10) NOT NULL, location VARCHAR(300) NOT NULL, days INT NOT NULL, duration INT NOT NULL, buffer_before INT NOT NULL, buffer_after INT NOT NULL, lead_minutes INT NOT NULL, created_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, booked_at DATETIME DEFAULT NULL, guest_name VARCHAR(120) NOT NULL, guest_email VARCHAR(200) NOT NULL, guest_phone VARCHAR(40) NOT NULL, message LONGTEXT NOT NULL, event_id INT DEFAULT NULL, owner_id INT NOT NULL, UNIQUE INDEX UNIQ_40FE5CAD5F37A13B (token), INDEX IDX_40FE5CAD71F7E88B (event_id), INDEX IDX_40FE5CAD7E3C61F9 (owner_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE booking_links ADD CONSTRAINT FK_40FE5CAD71F7E88B FOREIGN KEY (event_id) REFERENCES events (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE booking_links ADD CONSTRAINT FK_40FE5CAD7E3C61F9 FOREIGN KEY (owner_id) REFERENCES members (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE members ADD work_start INT DEFAULT 540 NOT NULL, ADD work_end INT DEFAULT 1020 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE booking_links DROP FOREIGN KEY FK_40FE5CAD71F7E88B');
        $this->addSql('ALTER TABLE booking_links DROP FOREIGN KEY FK_40FE5CAD7E3C61F9');
        $this->addSql('DROP TABLE booking_links');
        $this->addSql('ALTER TABLE members DROP work_start, DROP work_end');
    }
}
