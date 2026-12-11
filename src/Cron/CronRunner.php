<?php

declare(strict_types=1);

namespace App\Cron;

use App\Entity\AuditEntry;
use App\Entity\WorkspaceSettings;
use App\Install\InstallState;
use App\Service\Backup;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Hintergrundarbeit ohne Dienst: Ein Aufruf arbeitet höchstens etwa 20 Sekunden.
 * Eine Sperre in der Datenbank verhindert, dass zwei Läufe gleichzeitig arbeiten.
 */
final class CronRunner
{
    public const BUDGET_SECONDS = 20;

    public function __construct(
        private readonly Connection $db,
        private readonly EntityManagerInterface $em,
        private readonly InstallState $state,
        private readonly Backup $backup,
        private readonly \App\Mail\MailService $mail,
        private readonly \App\Calendar\GuestInvites $invites,
        private readonly \App\Calendar\Subscriptions $subs,
        private readonly LoggerInterface $logger,
        private readonly \App\Install\SchemaUpdater $schema,
        private readonly \App\Notes\NoteContent $notes,
        private readonly \App\Mail\MailRules $rules,
        private readonly \App\Calendar\PresenceHistory $presence,
        private readonly \App\Service\Team $team,
        private readonly \App\Security\Devices $devices,
        #[\Symfony\Component\DependencyInjection\Attribute\Autowire('%kernel.cache_dir%')] private readonly string $cacheDir = '',
    ) {}

    /** @return array{ran: bool, tasks: list<string>} */
    public function tick(?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        if (1 !== (int) $this->db->fetchOne("SELECT GET_LOCK('workspace_cron', 0)")) {
            return ['ran' => false, 'tasks' => []];
        }
        $start = microtime(true);
        $done = [];
        try {
            // Nach einem Update zuerst die Datenbank angleichen, noch bevor Einträge gelesen werden
            if ($this->state->isInstalled() && $this->schema->run() > 0) {
                $done[] = 'Datenbank aktualisiert';
            }
            $ws = $this->em->find(WorkspaceSettings::class, 1);
            if (null === $ws) {
                return ['ran' => true, 'tasks' => []];
            }
            $ws->setLastCronRun($now);
            $this->em->flush();
            if (!$this->state->isInstalled()) {
                return ['ran' => true, 'tasks' => ['erkannt']];
            }
            $left = fn () => self::BUDGET_SECONDS - (microtime(true) - $start);

            // Aufräumen (schnell, jedes Mal)
            $this->cleanup($now, $ws->getRetentionYears());
            $this->presence->fixPast($now->setTime(0, 0));
            $this->devices->cleanup();
            $done[] = 'aufgeräumt';

            // Postausgang erneut senden, dann ungelesene Mails je Konto zählen
            if ($this->mail->retryOutbox() > 0) {
                $done[] = 'gesendet';
            }
            $single = $this->team->isSingle();
            foreach ($this->em->getRepository(\App\Entity\MailAccount::class)->findBy([], ['id' => 'ASC']) as $acc) {
                if ($left() < 12) {
                    break;
                }
                // Gemeinsame Postfächer ruhen, solange der Workspace Single ist
                if ($single && $acc->isShared()) {
                    continue;
                }
                if (null !== $acc->getNextCheck() && $acc->getNextCheck() > $now) {
                    continue;
                }
                try {
                    $this->rules->run($acc, $now);
                    $acc->setUnread($this->mail->gateway($acc)->unreadInbox($acc));
                    $acc->ok();
                } catch (\Throwable) {
                    $acc->fail('Anmeldung beim Anbieter fehlgeschlagen.');
                }
                $this->em->flush();
            }
            $done[] = 'abgerufen';

            // Abonnierte Kalender alle 30 Minuten
            if ($left() > 12 && $this->subs->refreshDue(null, 3) > 0) {
                $done[] = 'Abos aktualisiert';
            }

            // Antworten von Gästen aus ihren Kalenderprogrammen, bei jedem Lauf (nur neue Mails werden geöffnet)
            if ($left() > 8 && $this->invites->processReplies(microtime(true) + $left() - 6) > 0) {
                $done[] = 'Antworten von Gästen';
            }

            // Nachts ab 2 Uhr einmal sichern
            $last = $ws->getLastBackup();
            $due = (int) $now->format('G') >= 2 && (null === $last || $last->format('Y-m-d') !== $now->format('Y-m-d'));
            if ($due && $left() > 10) {
                $this->backup->run();
                $ws->setLastBackup($now);
                $this->em->flush();
                $done[] = 'gesichert';
                // Bilder, die aus Notizen entfernt wurden
                foreach ($this->em->getRepository(\App\Entity\Note::class)->findAll() as $note) {
                    $this->notes->prune($note);
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('Cron: '.$e->getMessage(), ['exception' => $e]);
        } finally {
            $this->db->fetchOne("SELECT RELEASE_LOCK('workspace_cron')");
        }

        return ['ran' => true, 'tasks' => $done];
    }

    private function cleanup(\DateTimeImmutable $now, int $years): void
    {
        $f = static fn (\DateTimeImmutable $d) => $d->format('Y-m-d H:i:s');
        // Vergangener Urlaub und Homeoffice nach der eingestellten Frist, ganz abgesagte Termine ab dem Tag danach
        $this->db->executeStatement("DELETE FROM events WHERE kind = 'vac' AND ends_at < ?", [$f($now->modify("-$years years"))]);
        $this->db->executeStatement('DELETE FROM workplace WHERE day < ?', [$now->modify("-$years years")->format('Y-m-d')]);
        $this->db->executeStatement('DELETE FROM events WHERE cancelled_at IS NOT NULL AND ends_at < ? AND recurrence = ?', [$f($now->modify('-1 day')->setTime(0, 0)), '']);
        // Nicht gesendete Anhänge nach einem Tag
        foreach (glob($this->state->projectDir().'/var/uploads/*/*') ?: [] as $up) {
            if (filemtime($up) < $now->getTimestamp() - 86400) {
                @unlink($up);
            }
        }
        // Zwischenspeicher früherer Versionen
        $cur = realpath($this->cacheDir) ?: $this->cacheDir;
        foreach (glob(\dirname($cur).'/*', \GLOB_ONLYDIR) ?: [] as $dir) {
            if ($dir !== $cur && str_starts_with(basename($dir), basename(explode('-', $cur)[0]).'-') && filemtime($dir) < $now->getTimestamp() - 86400) {
                (new \Symfony\Component\Filesystem\Filesystem())->remove($dir);
            }
        }
        // Zwischenspeicher früherer Versionen (var/cache/prod-<Version>) nach einem Tag entfernen
        if ('' !== $this->cacheDir && is_dir($this->cacheDir)) {
            $env = (string) preg_replace('/-[^-]*$/', '', basename($this->cacheDir));
            foreach (glob(\dirname($this->cacheDir).'/'.$env.'*', \GLOB_ONLYDIR) ?: [] as $dir) {
                $old = basename($dir) === $env || str_starts_with(basename($dir), $env.'-');
                if ($old && realpath($dir) !== realpath($this->cacheDir) && filemtime($dir) < $now->getTimestamp() - 86400) {
                    (new \Symfony\Component\Filesystem\Filesystem())->remove($dir);
                }
            }
        }
        $this->db->executeStatement('DELETE FROM audit_log WHERE created_at < ?', [$now->modify('-'.AuditEntry::KEEP_DAYS.' days')->format('Y-m-d H:i:s')]);
        $this->db->executeStatement('DELETE FROM invitations WHERE expires_at < ?', [$now->modify('-7 days')->format('Y-m-d H:i:s')]);
        // Geräte ohne gültige Sitzung entfernen (abgelaufen oder abgemeldet)
        $this->db->executeStatement('DELETE ms FROM member_sessions ms LEFT JOIN sessions s ON s.sess_id = ms.session_id WHERE s.sess_id IS NULL AND ms.last_seen < ?', [$now->modify('-8 hours')->format('Y-m-d H:i:s')]);
    }
}
