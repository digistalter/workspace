<?php

declare(strict_types=1);

namespace App\Mail;

use App\Entity\MailAccount;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\Message;

/**
 * Zugriff auf echte Postfächer über IMAP (webklex/php-imap, reines PHP).
 * Je Anfrage eine Verbindung; Ordner mit besonderer Rolle erkennt der Workspace an den Merkmalen des Servers (\Sent, \Drafts …) oder am Namen.
 */
final class ImapGateway implements MailGateway
{
    /** @var array<int, Client> */
    private array $clients = [];

    public function __construct(private readonly \App\Security\NetGuard $guard) {}

    private function client(MailAccount $a): Client
    {
        $id = (int) $a->getId();
        if (isset($this->clients[$id])) {
            return $this->clients[$id];
        }
        // Keine Verbindungen ins interne Netz des Servers
        $this->guard->checkMailHost($a->getImapHost());
        $enc = match ($a->getImapSecurity()) { 'ssl' => 'ssl', 'starttls' => 'starttls', default => false };
        $cm = new ClientManager(['options' => ['fetch_order' => 'desc', 'soft_fail' => true, 'rfc822' => true]]);
        $c = $cm->make([
            'host' => $a->getImapHost(), 'port' => $a->getImapPort(), 'encryption' => $enc, 'validate_cert' => true,
            'username' => $a->getLogin(), 'password' => $a->getPassword(), 'protocol' => 'imap', 'timeout' => 20,
        ]);
        $c->connect();

        return $this->clients[$id] = $c;
    }

    public function test(MailAccount $a): ?string
    {
        try {
            $this->client($a)->getFolders(false);

            return null;
        } catch (\RuntimeException $e) {
            if (str_starts_with($e->getMessage(), 'Der Server') || str_starts_with($e->getMessage(), 'Bitte gib')) {
                return $e->getMessage();
            }
            $m = mb_strtolower($e->getMessage());

            return match (true) {
                str_contains($m, 'auth') || str_contains($m, 'login') || str_contains($m, 'credentials') => 'Anmeldung beim Anbieter fehlgeschlagen. Prüfe Benutzername und Passwort.',
                str_contains($m, 'certificate') => 'Das Zertifikat des Servers ist ungültig.',
                default => 'Keine Verbindung zum Server. Prüfe Adresse und Port.',
            };
        } catch (\Throwable $e) {
            $m = mb_strtolower($e->getMessage());

            return match (true) {
                str_contains($m, 'auth') || str_contains($m, 'login') || str_contains($m, 'credentials') => 'Anmeldung beim Anbieter fehlgeschlagen. Prüfe Benutzername und Passwort.',
                str_contains($m, 'certificate') => 'Das Zertifikat des Servers ist ungültig.',
                default => 'Keine Verbindung zum Server. Prüfe Adresse und Port.',
            };
        }
    }

    public function folders(MailAccount $a): array
    {
        $c = $this->client($a);
        $raw = $c->getConnection()->folders('', '*')->validatedData();
        $out = [];
        foreach ($raw as $path => $info) {
            $flags = array_map('strtolower', (array) ($info['flags'] ?? []));
            if (\in_array('\\noselect', $flags, true) || \in_array('\\nonexistent', $flags, true)) {
                continue;
            }
            $folder = $c->getFolderByPath((string) $path);
            if (null === $folder) {
                continue;
            }
            $st = [];
            try {
                $st = $folder->status();
            } catch (\Throwable) {
            }
            $name = $folder->name;
            $out[] = [
                'path' => (string) $path, 'name' => $name, 'parent' => str_contains((string) $path, (string) $info['delimiter']) ? substr((string) $path, 0, (int) strrpos((string) $path, (string) $info['delimiter'])) : '',
                'special' => self::special((string) $path, $flags),
                'unread' => (int) ($st['unseen'] ?? 0), 'total' => (int) ($st['messages'] ?? 0),
            ];
        }

        return $out;
    }

    /** @param list<string> $flags */
    private static function special(string $path, array $flags): string
    {
        $n = mb_strtolower(basename(str_replace('.', '/', $path)));
        return match (true) {
            'inbox' === mb_strtolower($path) => 'in',
            \in_array('\\sent', $flags, true) || \in_array($n, ['sent', 'gesendet', 'sent items', 'sent mail', 'gesendete objekte', 'gesendete elemente'], true) => 'se',
            \in_array('\\drafts', $flags, true) || \in_array($n, ['drafts', 'entwürfe', 'entwurf'], true) => 'dr',
            \in_array('\\trash', $flags, true) || \in_array($n, ['trash', 'papierkorb', 'gelöscht', 'deleted', 'deleted items', 'gelöschte elemente', 'gelöschte objekte'], true) => 'tr',
            \in_array('\\junk', $flags, true) || \in_array($n, ['junk', 'spam', 'junk-e-mail', 'unerwünscht'], true) => 'sp',
            \in_array('\\archive', $flags, true) || \in_array($n, ['archive', 'archiv'], true) => 'ar',
            default => '',
        };
    }

    public function list(MailAccount $a, string $folder, int $page, int $perPage, string $filter, string $query): array
    {
        $f = $this->client($a)->getFolderByPath($folder);
        if (null === $f) {
            return ['items' => [], 'total' => 0];
        }
        $q = $f->query()->setFetchBody(false)->fetchOrderDesc()->leaveUnread();
        $q = match ($filter) { 'unread' => $q->whereUnseen(), default => $q->whereAll() };
        if ('' !== $query) {
            $q = $f->query()->setFetchBody(false)->fetchOrderDesc()->leaveUnread()->whereText($query);
        }
        $total = $q->count();
        $items = [];
        foreach ($q->limit($perPage, $page)->get() as $m) {
            $items[] = self::summary($m);
        }
        if ('att' === $filter) {
            $items = array_values(array_filter($items, static fn ($i) => $i['att']));
        }

        return ['items' => $items, 'total' => $total];
    }

    /** @return array<string, mixed> */
    private static function summary(Message $m): array
    {
        $from = $m->getFrom()->first();
        $addr = static fn ($list) => array_map(static fn ($x) => ['name' => Mime::decode((string) ($x->personal ?? '')), 'addr' => mb_strtolower((string) ($x->mail ?? ''))], $list ? $list->all() : []);
        $refs = trim((string) $m->getReferences());

        return [
            'uid' => (int) $m->getUid(),
            'from' => Mime::decode((string) ($from->personal ?? '')) ?: (string) ($from->mail ?? ''),
            'fromAddr' => mb_strtolower((string) ($from->mail ?? '')),
            'to' => $addr($m->getTo()), 'cc' => $addr($m->getCc()),
            'subject' => Mime::decode((string) $m->getSubject()),
            'date' => ($m->getDate()->toDate())->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format(DATE_ATOM),
            'seen' => $m->hasFlag('seen'),
            'att' => str_contains(strtolower((string) $m->getHeader()?->raw), 'multipart/mixed'),
            'messageId' => trim((string) $m->getMessageId(), '<> '),
            'inReplyTo' => trim((string) $m->getInReplyTo(), '<> '),
            'references' => '' === $refs ? [] : array_map(static fn ($r) => trim($r, '<> '), preg_split('/\s+/', $refs) ?: []),
            'preview' => '',
        ];
    }

    public function message(MailAccount $a, string $folder, int $uid, bool $markSeen): ?array
    {
        $f = $this->client($a)->getFolderByPath($folder);
        if (null === $f) {
            return null;
        }
        $m = $f->query()->getMessageByUid($uid);
        if ($markSeen) {
            $m->setFlag('Seen');
        }
        $atts = [];
        foreach ($m->getAttachments() as $i => $att) {
            $atts[] = ['index' => $i, 'name' => Mime::decode((string) $att->name), 'size' => (int) $att->size, 'mime' => (string) $att->getMimeType(), 'inline' => 'inline' === strtolower((string) $att->disposition), 'cid' => trim((string) $att->id, '<>')];
        }

        return self::summary($m) + ['seen' => true, 'html' => $m->hasHTMLBody() ? $m->getHTMLBody() : '', 'text' => $m->hasTextBody() ? $m->getTextBody() : '', 'attachments' => $atts];
    }

    public function attachment(MailAccount $a, string $folder, int $uid, int $index): ?array
    {
        $m = $this->client($a)->getFolderByPath($folder)?->query()->getMessageByUid($uid);
        $att = $m?->getAttachments()->get($index);
        if (null === $att) {
            return null;
        }

        return ['name' => Mime::decode((string) $att->name), 'mime' => (string) $att->getMimeType(), 'data' => (string) $att->content];
    }

    public function setSeen(MailAccount $a, string $folder, array $uids, bool $seen): void
    {
        $f = $this->client($a)->getFolderByPath($folder);
        foreach ($uids as $uid) {
            $m = $f?->query()->getMessageByUid($uid);
            $seen ? $m?->setFlag('Seen') : $m?->unsetFlag('Seen');
        }
    }

    public function move(MailAccount $a, string $folder, array $uids, string $target): array
    {
        $c = $this->client($a);
        $f = $c->getFolderByPath($folder);
        $new = [];
        $lost = [];
        foreach ($uids as $uid) {
            $m = $f?->query()->getMessageByUid($uid);
            if (null === $m) {
                continue;
            }
            $id = trim((string) $m->getMessageId(), '<> ');
            $moved = $m->move($target, true);
            if (null !== $moved) {
                $new[] = (int) $moved->getUid();
            } elseif ('' !== $id) {
                $lost[] = $id;
            }
        }
        // Ohne Rückmeldung des Servers: im Zielordner über die Message-ID suchen
        $t = $lost ? $c->getFolderByPath($target) : null;
        foreach ($lost as $id) {
            foreach ($t?->query()->setFetchBody(false)->leaveUnread()->whereMessageId('<'.$id.'>')->get() ?? [] as $m) {
                $new[] = (int) $m->getUid();
            }
        }

        return $new;
    }

    public function delete(MailAccount $a, string $folder, array $uids): void
    {
        $f = $this->client($a)->getFolderByPath($folder);
        foreach ($uids as $uid) {
            $f?->query()->getMessageByUid($uid)->delete(true);
        }
    }

    public function append(MailAccount $a, string $folder, string $raw, bool $seen): void
    {
        $this->client($a)->getFolderByPath($folder)?->appendMessage($raw, $seen ? ['\\Seen'] : null);
    }

    public function createFolder(MailAccount $a, string $path): void { $this->client($a)->createFolder($path, true, true); }
    public function renameFolder(MailAccount $a, string $path, string $newPath): void { $this->client($a)->getFolderByPath($path)?->rename($newPath); }
    public function deleteFolder(MailAccount $a, string $path): void { $this->client($a)->getFolderByPath($path)?->delete(); }

    public function findBySubject(MailAccount $a, string $folder, string $subject): array
    {
        $f = $this->client($a)->getFolderByPath($folder);
        if (null === $f || '' === trim($subject)) {
            return [];
        }
        $out = [];
        foreach ($f->query()->setFetchBody(false)->leaveUnread()->whereSubject($subject)->limit(30)->get() as $m) {
            $out[] = self::summary($m);
        }

        return $out;
    }

    public function unreadInbox(MailAccount $a): int
    {
        $st = $this->client($a)->getFolderByPath('INBOX')?->status() ?? [];

        return (int) ($st['unseen'] ?? 0);
    }

    public function inboxSince(MailAccount $a, ?int $uid): array
    {
        $f = $this->client($a)->getFolderByPath('INBOX');
        if (null === $f) {
            return ['items' => [], 'max' => (int) $uid];
        }
        if (null === $uid) {
            return ['items' => [], 'max' => max(0, (int) ($f->status()['uidnext'] ?? 1) - 1)];
        }
        $items = [];
        $max = $uid;
        // „n:*“ liefert immer mindestens die letzte Mail, auch wenn sie älter ist
        foreach ($f->query()->setFetchBody(false)->leaveUnread()->whereUid(($uid + 1).':*')->get() as $m) {
            if ((int) $m->getUid() > $uid) {
                $items[] = self::summary($m);
                $max = max($max, (int) $m->getUid());
            }
        }

        return ['items' => $items, 'max' => $max];
    }
}
