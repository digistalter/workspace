<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Nur noch Aufgaben: Schritte werden eigene Aufgaben, Vorlagen entfallen.
 * Ein Arbeitsblock nimmt statt gewählter Schritte die neuen Aufgaben auf.
 */
final class Version20261213120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Aufgaben ohne Schritte und Vorlagen: Schritte werden eigene Aufgaben';
    }

    public function up(Schema $schema): void
    {
        $db = $this->connection;
        $tasks = $db->fetchAllAssociative("SELECT id, owner_id, assignee_id, accepted, mode, due, items, done_at, created_at FROM tasks WHERE items <> '[]'");
        $picks = $db->fetchAllAssociative('SELECT id, event_id, task_id, occ, steps FROM block_tasks WHERE steps IS NOT NULL');
        $next = (int) $db->fetchOne('SELECT COALESCE(MAX(id), 0) FROM tasks') + 1;
        $now = date('Y-m-d H:i:s');

        // Jeder Schritt wird eine Aufgabe: gleiche Fälligkeit, zuständig ist die Person des Schritts, sonst die der Aufgabe
        $map = [];
        foreach ($tasks as $t) {
            $items = json_decode((string) $t['items'], true);
            if (!\is_array($items)) {
                continue;
            }
            $allDone = [] !== $items;
            foreach ($items as $x) {
                $title = mb_substr(trim((string) ($x['t'] ?? '')), 0, 200);
                if ('' === $title) {
                    continue;
                }
                $who = isset($x['who']) ? (int) $x['who'] : null;
                $assignee = $who ?? (int) $t['assignee_id'];
                $accepted = null === $who ? (bool) $t['accepted'] : (bool) ($x['ok'] ?? true);
                $done = (bool) ($x['done'] ?? false);
                $allDone = $allDone && $done;
                $news = $accepted || $assignee === (int) $t['owner_id'] ? [] : [(string) $assignee => ['k' => 'new', 'by' => (int) $t['owner_id']]];
                $this->addSql(
                    'INSERT INTO tasks (id, owner_id, assignee_id, accepted, title, note, items, mode, due, spent, done, done_at, news, created_at, touched_at) VALUES (?, ?, ?, ?, ?, \'\', \'[]\', ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$next, $t['owner_id'], $assignee, (int) $accepted, $title, $t['mode'], $t['due'], isset($x['min']) ? (int) $x['min'] : null,
                        (int) $done, $done ? ($t['done_at'] ?? $now) : null, json_encode($news), $t['created_at'], $now],
                );
                if (isset($x['id'])) {
                    $map[(int) $t['id']][(int) $x['id']] = $next;
                }
                ++$next;
            }
            // Die Aufgabe selbst bleibt; erledigt, wenn alle Schritte erledigt waren
            $this->addSql('UPDATE tasks SET done = ?, done_at = ? WHERE id = ?', [(int) $allDone, $allDone ? ($t['done_at'] ?? $now) : null, $t['id']]);
        }

        // Arbeitsblöcke: statt der gewählten Schritte deren neue Aufgaben
        foreach ($picks as $p) {
            $steps = json_decode((string) $p['steps'], true);
            foreach (\is_array($steps) ? $steps : [] as $sid) {
                $tid = $map[(int) $p['task_id']][(int) $sid] ?? null;
                if (null !== $tid) {
                    $this->addSql('INSERT INTO block_tasks (event_id, task_id, occ) VALUES (?, ?, ?)', [$p['event_id'], $tid, $p['occ']]);
                }
            }
            $this->addSql('DELETE FROM block_tasks WHERE id = ?', [$p['id']]);
        }

        $this->addSql('ALTER TABLE tasks DROP items');
        $this->addSql('ALTER TABLE block_tasks DROP steps');
        $this->addSql('ALTER TABLE task_templates DROP FOREIGN KEY FK_1002B0DF7597D3FE');
        $this->addSql('DROP TABLE task_templates');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("ALTER TABLE tasks ADD items JSON NOT NULL DEFAULT '[]'");
        $this->addSql('ALTER TABLE block_tasks ADD steps JSON DEFAULT NULL');
        $this->addSql("CREATE TABLE task_templates (id INT AUTO_INCREMENT NOT NULL, title VARCHAR(200) NOT NULL, note LONGTEXT DEFAULT '' NOT NULL, items JSON NOT NULL, created_at DATETIME NOT NULL, member_id INT NOT NULL, INDEX IDX_1002B0DF7597D3FE (member_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4");
        $this->addSql('ALTER TABLE task_templates ADD CONSTRAINT FK_1002B0DF7597D3FE FOREIGN KEY (member_id) REFERENCES members (id) ON DELETE CASCADE');
    }
}
