<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261130122800 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Postfächer und Signaturen verwaltet der Admin';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        // Postfächer richtet nur noch der Admin ein: bisher eigene Konten werden vom Admin verwaltet
        $this->addSql("UPDATE mail_accounts SET kind = 'protected' WHERE kind = 'own'");
        // Signatur gilt jetzt pro Person: bisherige Signatur des ersten Kontos übernehmen
        $this->addSql("UPDATE members m SET m.signature = (SELECT a.signature FROM mail_accounts a WHERE a.owner_id = m.id AND a.signature <> '' ORDER BY a.position, a.id LIMIT 1) WHERE (m.signature IS NULL OR m.signature = '') AND EXISTS (SELECT 1 FROM mail_accounts b WHERE b.owner_id = m.id AND b.signature <> '')");
        $this->addSql('ALTER TABLE mail_accounts DROP signature');
        $this->addSql('ALTER TABLE workspace DROP signature_mode');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE mail_accounts ADD signature LONGTEXT DEFAULT \'\' NOT NULL');
        $this->addSql('ALTER TABLE workspace ADD signature_mode VARCHAR(8) DEFAULT \'own\' NOT NULL');
    }
}
