<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Aufgaben: Hinweise je Person (neu zugeteilt, erledigt) statt „gesehen“';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tasks ADD news JSON DEFAULT NULL');
        // Noch nicht geöffnete Zuteilungen bleiben neu
        $this->addSql("UPDATE tasks SET news = IF(seen = 0 AND assignee_id <> owner_id, JSON_OBJECT(CAST(assignee_id AS CHAR), JSON_OBJECT('k', 'new', 'by', owner_id)), JSON_OBJECT())");
        $this->addSql('ALTER TABLE tasks MODIFY news JSON NOT NULL, DROP seen');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tasks ADD seen TINYINT DEFAULT 1 NOT NULL');
        $this->addSql("UPDATE tasks SET seen = IF(JSON_CONTAINS_PATH(news, 'one', CONCAT('$.\"', assignee_id, '\"')), 0, 1)");
        $this->addSql('ALTER TABLE tasks DROP news');
    }
}
