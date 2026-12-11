<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261211080000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Homeoffice-Geschichte ab dem Update; Terminlinks dauerhaft, mit mehreren Arten und Grenze je Tag; Geräte mit eigenem „Angemeldet bleiben“; gearbeitete Zeit an Aufgaben';
    }

    public function up(Schema $schema): void
    {
        // Die Geschichte beginnt heute, rückwirkend wird nichts erfunden
        $this->addSql('ALTER TABLE workspace ADD presence_since DATE DEFAULT NULL, ADD presence_fixed DATE DEFAULT NULL');
        $this->addSql('UPDATE workspace SET presence_since = CURDATE(), presence_fixed = CURDATE() - INTERVAL 1 DAY');

        // Kein Resturlaub mehr: jedes Jahr beginnt mit den vollen Tagen
        $this->addSql('ALTER TABLE members DROP carry_over');

        // Aufgaben: gearbeitete Zeit (Unteraufgaben tragen sie im JSON selbst)
        $this->addSql('ALTER TABLE tasks ADD spent INT DEFAULT NULL');

        // Angemeldete Geräte: „Angemeldet bleiben“ je Gerät beenden können
        $this->addSql('ALTER TABLE member_sessions ADD remember_series VARCHAR(88) DEFAULT NULL');

        // Gebuchte Termine merken sich ihren Link; der Link selbst speichert keine Buchung mehr
        $this->addSql('ALTER TABLE events ADD booked TINYINT DEFAULT 0 NOT NULL, ADD booking_link_id INT DEFAULT NULL');
        $this->addSql('UPDATE events e JOIN booking_links l ON l.event_id = e.id SET e.booked = 1, e.booking_link_id = l.id');
        $this->addSql('ALTER TABLE events ADD CONSTRAINT FK_5387574AF71A4751 FOREIGN KEY (booking_link_id) REFERENCES booking_links (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_5387574AF71A4751 ON events (booking_link_id)');

        // Arten als Liste, Videolink und Adresse getrennt; Links laufen nicht mehr ab
        $this->addSql("ALTER TABLE booking_links ADD kinds VARCHAR(20) DEFAULT 'video' NOT NULL, ADD video_url VARCHAR(300) DEFAULT '' NOT NULL, ADD address VARCHAR(300) DEFAULT '' NOT NULL, ADD max_per_day INT DEFAULT 0 NOT NULL");
        $this->addSql("UPDATE booking_links SET kinds = kind, video_url = IF(kind = 'video', location, ''), address = IF(kind = 'place', location, '')");
        $this->addSql('ALTER TABLE booking_links DROP FOREIGN KEY FK_40FE5CAD71F7E88B');
        $this->addSql('DROP INDEX IDX_40FE5CAD71F7E88B ON booking_links');
        $this->addSql('ALTER TABLE booking_links DROP kind, DROP location, DROP expires_at, DROP booked_at, DROP guest_name, DROP guest_email, DROP guest_phone, DROP message, DROP event_id');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("ALTER TABLE booking_links ADD kind VARCHAR(10) DEFAULT 'video' NOT NULL, ADD location VARCHAR(300) DEFAULT '' NOT NULL, ADD expires_at DATETIME DEFAULT NULL, ADD booked_at DATETIME DEFAULT NULL, ADD guest_name VARCHAR(120) DEFAULT '' NOT NULL, ADD guest_email VARCHAR(200) DEFAULT '' NOT NULL, ADD guest_phone VARCHAR(40) DEFAULT '' NOT NULL, ADD message LONGTEXT DEFAULT NULL, ADD event_id INT DEFAULT NULL");
        $this->addSql("UPDATE booking_links SET kind = SUBSTRING_INDEX(kinds, ',', 1), location = IF(SUBSTRING_INDEX(kinds, ',', 1) = 'place', address, video_url), expires_at = NOW() + INTERVAL days DAY");
        $this->addSql('ALTER TABLE booking_links DROP kinds, DROP video_url, DROP address, DROP max_per_day');
        $this->addSql('UPDATE booking_links l JOIN events e ON e.booking_link_id = l.id SET l.event_id = e.id, l.booked_at = NOW()');
        $this->addSql('ALTER TABLE booking_links ADD CONSTRAINT FK_40FE5CAD71F7E88B FOREIGN KEY (event_id) REFERENCES events (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_40FE5CAD71F7E88B ON booking_links (event_id)');
        $this->addSql('ALTER TABLE events DROP FOREIGN KEY FK_5387574AF71A4751');
        $this->addSql('DROP INDEX IDX_5387574AF71A4751 ON events');
        $this->addSql('ALTER TABLE events DROP booked, DROP booking_link_id');
        $this->addSql('ALTER TABLE member_sessions DROP remember_series');
        $this->addSql('ALTER TABLE tasks DROP spent');
        $this->addSql("ALTER TABLE members ADD carry_over NUMERIC(5, 1) DEFAULT '0.0' NOT NULL");
        $this->addSql('ALTER TABLE workspace DROP presence_since, DROP presence_fixed');
    }
}
