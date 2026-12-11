<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Aufgaben als Backlog: Zuteilungen annehmen, Schritte mit fester Kennung, Arbeitsblöcke mit mehreren Aufgaben,
 * Vorlagen statt Routinen.
 */
final class Version20261211090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Aufgaben: Annehmen/Ablehnen, Arbeitsblöcke mit mehreren Aufgaben und Schritten, Vorlagen statt Routinen';
    }

    public function up(Schema $schema): void
    {
        $db = $this->connection;
        // Bestehende Daten lesen, bevor sich etwas ändert
        $tasks = $db->fetchAllAssociative('SELECT id, owner_id, title, note, mode, items, created_at FROM tasks');
        $routines = $db->fetchAllAssociative('SELECT member_id, name, tasks FROM routines');
        $blocks = $db->fetchAllAssociative('SELECT e.id, e.task_id, e.task_items, e.starts_at, e.recurrence FROM events e WHERE e.task_id IS NOT NULL');

        $this->addSql('CREATE TABLE block_tasks (id INT AUTO_INCREMENT NOT NULL, steps JSON DEFAULT NULL, occ DATE DEFAULT NULL, event_id INT NOT NULL, task_id INT NOT NULL, INDEX IDX_9749A37171F7E88B26A15D89 (event_id, occ), INDEX IDX_9749A37171F7E88B (event_id), INDEX IDX_9749A3718DB60186 (task_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql("CREATE TABLE task_templates (id INT AUTO_INCREMENT NOT NULL, title VARCHAR(200) NOT NULL, note LONGTEXT DEFAULT '' NOT NULL, items JSON NOT NULL, created_at DATETIME NOT NULL, member_id INT NOT NULL, INDEX IDX_1002B0DF7597D3FE (member_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4");
        $this->addSql('ALTER TABLE block_tasks ADD CONSTRAINT FK_9749A37171F7E88B FOREIGN KEY (event_id) REFERENCES events (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE block_tasks ADD CONSTRAINT FK_9749A3718DB60186 FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE task_templates ADD CONSTRAINT FK_1002B0DF7597D3FE FOREIGN KEY (member_id) REFERENCES members (id) ON DELETE CASCADE');
        // Bestehende Zuteilungen gelten als angenommen
        $this->addSql('ALTER TABLE tasks ADD accepted TINYINT DEFAULT 1 NOT NULL');

        // Schritte bekommen eine feste Kennung (1, 2, …) und gelten als angenommen
        $routineIds = [];
        $stepIds = [];
        foreach ($tasks as $t) {
            $items = json_decode((string) $t['items'], true) ?: [];
            $out = [];
            foreach (array_values($items) as $i => $x) {
                $out[] = ['id' => $i + 1, 't' => (string) ($x['t'] ?? ''), 'who' => isset($x['who']) ? (int) $x['who'] : null, 'ok' => true,
                    'done' => (bool) ($x['done'] ?? false), 'min' => isset($x['min']) ? (int) $x['min'] : null];
            }
            $stepIds[(int) $t['id']] = array_column($out, 'id');
            if ('routine' === $t['mode']) {
                // Routinen werden zu Vorlagen der Person
                $routineIds[] = (int) $t['id'];
                $this->addSql('INSERT INTO task_templates (member_id, title, note, items, created_at) VALUES (?, ?, ?, ?, ?)',
                    [$t['owner_id'], $t['title'], $t['note'], json_encode(array_column($out, 't')), $t['created_at']]);
                continue;
            }
            $this->addSql('UPDATE tasks SET items = ? WHERE id = ?', [json_encode($out), $t['id']]);
        }
        foreach ($routines as $r) {
            $this->addSql('INSERT INTO task_templates (member_id, title, note, items, created_at) VALUES (?, ?, \'\', ?, NOW())',
                [$r['member_id'], $r['name'], json_encode(array_values(json_decode((string) $r['tasks'], true) ?: []))]);
        }

        // Arbeitsblöcke behalten ihre Aufgabe mit den gewählten Schritten (Index → Kennung); Serien für alle Termine
        foreach ($blocks as $b) {
            $tid = (int) $b['task_id'];
            if (\in_array($tid, $routineIds, true) || !isset($stepIds[$tid])) {
                continue;
            }
            $picked = null === $b['task_items'] ? null : json_decode((string) $b['task_items'], true);
            $steps = [] === $stepIds[$tid] ? null : (\is_array($picked) ? array_values(array_map(static fn ($i) => (int) $i + 1, array_filter($picked, static fn ($i) => isset($stepIds[$tid][(int) $i])))) : $stepIds[$tid]);
            if ([] === $steps) {
                continue;
            }
            $this->addSql('INSERT INTO block_tasks (event_id, task_id, occ, steps) VALUES (?, ?, NULL, ?)', [$b['id'], $tid, null === $steps ? null : json_encode($steps)]);
        }
        foreach ($routineIds as $id) {
            $this->addSql('DELETE FROM tasks WHERE id = ?', [$id]);
        }

        $this->addSql('ALTER TABLE routines DROP FOREIGN KEY FK_74F54E327597D3FE');
        $this->addSql('DROP TABLE routines');
        $this->addSql('ALTER TABLE events DROP FOREIGN KEY FK_5387574A8DB60186');
        $this->addSql('DROP INDEX IDX_5387574A8DB60186 ON events');
        $this->addSql('ALTER TABLE events DROP task_items, DROP task_id');
        $this->addSql("UPDATE tasks SET mode = 'open' WHERE mode NOT IN ('due', 'open')");
        $this->addSql('ALTER TABLE tasks DROP rhythm, DROP rday, DROP periods');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("ALTER TABLE tasks ADD rhythm VARCHAR(10) DEFAULT '' NOT NULL, ADD rday INT DEFAULT NULL, ADD periods JSON DEFAULT NULL, DROP accepted");
        $this->addSql('ALTER TABLE events ADD task_items JSON DEFAULT NULL, ADD task_id INT DEFAULT NULL');
        // Je Block die erste Aufgabe
        $this->addSql('UPDATE events e JOIN (SELECT event_id, MIN(task_id) AS t FROM block_tasks GROUP BY event_id) b ON b.event_id = e.id SET e.task_id = b.t');
        $this->addSql('ALTER TABLE events ADD CONSTRAINT FK_5387574A8DB60186 FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_5387574A8DB60186 ON events (task_id)');
        $this->addSql('CREATE TABLE routines (id INT AUTO_INCREMENT NOT NULL, tasks JSON NOT NULL, name VARCHAR(200) NOT NULL, minutes INT NOT NULL, member_id INT NOT NULL, INDEX IDX_74F54E327597D3FE (member_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE routines ADD CONSTRAINT FK_74F54E327597D3FE FOREIGN KEY (member_id) REFERENCES members (id) ON DELETE CASCADE');
        $this->addSql('INSERT INTO routines (member_id, name, minutes, tasks) SELECT member_id, title, 60, items FROM task_templates');
        $this->addSql('ALTER TABLE block_tasks DROP FOREIGN KEY FK_9749A37171F7E88B');
        $this->addSql('ALTER TABLE block_tasks DROP FOREIGN KEY FK_9749A3718DB60186');
        $this->addSql('ALTER TABLE task_templates DROP FOREIGN KEY FK_1002B0DF7597D3FE');
        $this->addSql('DROP TABLE block_tasks');
        $this->addSql('DROP TABLE task_templates');
    }
}
