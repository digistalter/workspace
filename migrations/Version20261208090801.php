<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261208090801 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Aufgaben: angehängte Notizen und Verlauf';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE task_notes (task_id INT NOT NULL, note_id INT NOT NULL, INDEX IDX_C6BFBDAC8DB60186 (task_id), INDEX IDX_C6BFBDAC26ED0855 (note_id), PRIMARY KEY (task_id, note_id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE task_notes ADD CONSTRAINT FK_C6BFBDAC8DB60186 FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE task_notes ADD CONSTRAINT FK_C6BFBDAC26ED0855 FOREIGN KEY (note_id) REFERENCES notes (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE tasks ADD log JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE task_notes DROP FOREIGN KEY FK_C6BFBDAC8DB60186');
        $this->addSql('ALTER TABLE task_notes DROP FOREIGN KEY FK_C6BFBDAC26ED0855');
        $this->addSql('DROP TABLE task_notes');
        $this->addSql('ALTER TABLE tasks DROP log');
    }
}
