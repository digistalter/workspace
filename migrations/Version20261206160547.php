<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261206160547 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Aufgaben als eigene Einträge; Arbeitsblöcke zeigen auf ihre Aufgabe';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE tasks (id INT AUTO_INCREMENT NOT NULL, title VARCHAR(200) NOT NULL, note LONGTEXT DEFAULT \'\' NOT NULL, mode VARCHAR(10) NOT NULL, due DATE DEFAULT NULL, rhythm VARCHAR(10) DEFAULT \'\' NOT NULL, rday INT DEFAULT NULL, items JSON NOT NULL, done TINYINT DEFAULT 0 NOT NULL, periods JSON DEFAULT NULL, seen TINYINT DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL, touched_at DATETIME NOT NULL, done_at DATETIME DEFAULT NULL, owner_id INT NOT NULL, assignee_id INT NOT NULL, INDEX IDX_505865977E3C61F9 (owner_id), INDEX IDX_5058659759EC7D60 (assignee_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE tasks ADD CONSTRAINT FK_505865977E3C61F9 FOREIGN KEY (owner_id) REFERENCES members (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE tasks ADD CONSTRAINT FK_5058659759EC7D60 FOREIGN KEY (assignee_id) REFERENCES members (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE events ADD task_items JSON DEFAULT NULL, ADD task_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE events ADD CONSTRAINT FK_5387574A8DB60186 FOREIGN KEY (task_id) REFERENCES tasks (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_5387574A8DB60186 ON events (task_id)');
    }

    /** Bestehende Aufgabenblöcke bekommen je eine Aufgabe; wiederkehrende werden Routinen (mit ihren Häkchen) */
    public function postUp(Schema $schema): void
    {
        $db = $this->connection;
        foreach ($db->fetchAllAssociative("SELECT id, owner_id, title, note, starts_at, ends_at, all_day, recurrence, tasks, task_state, updated_at FROM events WHERE kind = 'task'") as $e) {
            $items = array_map(static fn ($x) => ['t' => (string) ($x['t'] ?? ''), 'who' => null, 'done' => (bool) ($x['done'] ?? false)], json_decode((string) $e['tasks'], true) ?: []);
            $start = new \DateTimeImmutable((string) $e['starts_at']);
            $end = new \DateTimeImmutable((string) $e['ends_at']);
            $rec = (string) $e['recurrence'];
            [$mode, $rhythm, $rday] = match ($rec) {
                '' => ['due', '', null],
                'daily' => ['routine', 'daily', null],
                'weekly', 'biweekly' => ['routine', 'weekly', (int) $start->format('N') - 1],
                'monthly' => ['routine', 'monthly', (int) $start->format('j')],
                default => ['open', '', null],
            };
            $periods = null;
            if ('routine' === $mode) {
                $periods = [];
                foreach (json_decode((string) ($e['task_state'] ?? ''), true) ?: [] as $occ => $state) {
                    $d = new \DateTimeImmutable((string) $occ);
                    $periods[match ($rhythm) { 'daily' => $d->format('Y-m-d'), 'monthly' => $d->format('Y-m'), default => $d->format('o-\\WW') }] = array_map('boolval', (array) $state);
                }
                $items = array_map(static fn ($x) => ['done' => false] + $x, $items);
            }
            $done = 'due' === $mode && $items && !\in_array(false, array_column($items, 'done'), true);
            $db->insert('tasks', [
                'owner_id' => $e['owner_id'], 'assignee_id' => $e['owner_id'], 'title' => $e['title'], 'note' => '',
                'mode' => $mode, 'due' => 'due' === $mode ? ($e['all_day'] ? $end : $end->modify('-1 second'))->format('Y-m-d') : null,
                'rhythm' => $rhythm, 'rday' => $rday, 'items' => json_encode($items), 'done' => 0,
                'periods' => null === $periods ? null : json_encode($periods), 'seen' => 1,
                'created_at' => $start->format('Y-m-d H:i:s'), 'touched_at' => $e['updated_at'], 'done_at' => $done ? $e['updated_at'] : null,
            ]);
            $db->update('events', ['task_id' => $db->lastInsertId()], ['id' => $e['id']]);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE tasks DROP FOREIGN KEY FK_505865977E3C61F9');
        $this->addSql('ALTER TABLE tasks DROP FOREIGN KEY FK_5058659759EC7D60');
        $this->addSql('DROP TABLE tasks');
        $this->addSql('ALTER TABLE events DROP FOREIGN KEY FK_5387574A8DB60186');
        $this->addSql('DROP INDEX IDX_5387574A8DB60186 ON events');
        $this->addSql('ALTER TABLE events DROP task_items, DROP task_id');
    }
}
