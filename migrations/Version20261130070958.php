<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261130070958 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE routines (id INT AUTO_INCREMENT NOT NULL, tasks JSON NOT NULL, name VARCHAR(200) NOT NULL, minutes INT NOT NULL, member_id INT NOT NULL, INDEX IDX_74F54E327597D3FE (member_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE subscription_events (id INT AUTO_INCREMENT NOT NULL, title VARCHAR(200) NOT NULL, location VARCHAR(300) NOT NULL, starts_at DATETIME NOT NULL, ends_at DATETIME NOT NULL, all_day TINYINT NOT NULL, subscription_id INT NOT NULL, INDEX IDX_9A714FCD55A0507C (starts_at), INDEX IDX_9A714FCD9A1887DC (subscription_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE subscriptions (id INT AUTO_INCREMENT NOT NULL, fetched_at DATETIME DEFAULT NULL, error VARCHAR(200) DEFAULT NULL, etag VARCHAR(200) DEFAULT \'\' NOT NULL, url VARCHAR(1000) NOT NULL, name VARCHAR(120) NOT NULL, color VARCHAR(9) NOT NULL, member_id INT NOT NULL, INDEX IDX_4778A017597D3FE (member_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE routines ADD CONSTRAINT FK_74F54E327597D3FE FOREIGN KEY (member_id) REFERENCES members (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE subscription_events ADD CONSTRAINT FK_9A714FCD9A1887DC FOREIGN KEY (subscription_id) REFERENCES subscriptions (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE subscriptions ADD CONSTRAINT FK_4778A017597D3FE FOREIGN KEY (member_id) REFERENCES members (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE routines DROP FOREIGN KEY FK_74F54E327597D3FE');
        $this->addSql('ALTER TABLE subscription_events DROP FOREIGN KEY FK_9A714FCD9A1887DC');
        $this->addSql('ALTER TABLE subscriptions DROP FOREIGN KEY FK_4778A017597D3FE');
        $this->addSql('DROP TABLE routines');
        $this->addSql('DROP TABLE subscription_events');
        $this->addSql('DROP TABLE subscriptions');
    }
}
