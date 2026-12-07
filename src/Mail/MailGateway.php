<?php

declare(strict_types=1);

namespace App\Mail;

use App\Entity\MailAccount;

/**
 * Zugriff auf ein Postfach. Echte Postfächer laufen über IMAP (ImapGateway),
 * das Beispielpostfach der Entwicklung über Dateien (DemoGateway).
 *
 * Eine Nachricht in Listen: array{uid: int, from: string, fromAddr: string, to: list<array{name: string, addr: string}>, cc: list<array{name: string, addr: string}>,
 *   subject: string, date: string, seen: bool, att: bool, messageId: string, inReplyTo: string, references: list<string>, preview: string}
 */
interface MailGateway
{
    /** Gibt null zurück, wenn die Anmeldung klappt, sonst eine verständliche Fehlermeldung. */
    public function test(MailAccount $a): ?string;

    /** @return list<array{path: string, name: string, special: string, unread: int, total: int}> */
    public function folders(MailAccount $a): array;

    /** @return array{items: list<array<string, mixed>>, total: int} */
    public function list(MailAccount $a, string $folder, int $page, int $perPage, string $filter, string $query): array;

    /** @return array<string, mixed>|null Nachricht mit html, text und attachments (index, name, size, mime) */
    public function message(MailAccount $a, string $folder, int $uid, bool $markSeen): ?array;

    /** @return array{name: string, mime: string, data: string}|null */
    public function attachment(MailAccount $a, string $folder, int $uid, int $index): ?array;

    /** @param list<int> $uids */
    public function setSeen(MailAccount $a, string $folder, array $uids, bool $seen): void;

    /**
     * Verschieben; liefert die neuen UIDs im Zielordner (für Rückgängig).
     *
     * @param list<int> $uids
     *
     * @return list<int>
     */
    public function move(MailAccount $a, string $folder, array $uids, string $target): array;

    /**
     * Endgültig löschen.
     *
     * @param list<int> $uids
     */
    public function delete(MailAccount $a, string $folder, array $uids): void;

    public function append(MailAccount $a, string $folder, string $raw, bool $seen): void;

    public function createFolder(MailAccount $a, string $path): void;

    public function renameFolder(MailAccount $a, string $path, string $newPath): void;

    public function deleteFolder(MailAccount $a, string $path): void;

    /**
     * Nachrichten in einem Ordner, die zu einer Unterhaltung gehören (für Gesendet).
     *
     * @return list<array<string, mixed>>
     */
    public function findBySubject(MailAccount $a, string $folder, string $subject): array;

    public function unreadInbox(MailAccount $a): int;

    /**
     * Neue Mails im Posteingang nach einer UID (für Regeln). Ohne UID nur die höchste vorhandene.
     *
     * @return array{items: list<array<string, mixed>>, max: int}
     */
    public function inboxSince(MailAccount $a, ?int $uid): array;
}
