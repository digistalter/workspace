<?php

declare(strict_types=1);

namespace App\Mail;

use App\Entity\MailAccount;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mime\Email;

/**
 * Nur für Entwicklung und Tests: ein Beispielpostfach in einer Datei (var/demo-mail/<Umgebung>/<Konto>.json).
 * Verhält sich nach außen wie ein IMAP-Postfach, damit sich die Oberfläche ohne echten Server prüfen lässt.
 */
final class DemoGateway implements MailGateway
{
    public function __construct(#[Autowire('%kernel.project_dir%/var/demo-mail/%kernel.environment%')] private readonly string $dir) {}

    /** @return array{folders: array<string, array{name: string, special: string, messages: list<array<string, mixed>>}>, next: int} */
    private function load(MailAccount $a): array
    {
        $f = $this->file($a);
        if (!is_file($f)) {
            $d = ['next' => 1, 'folders' => []];
            foreach ([['INBOX', 'Posteingang', 'in'], ['Drafts', 'Entwürfe', 'dr'], ['Sent', 'Gesendet', 'se'], ['Archive', 'Archiv', 'ar'], ['Junk', 'Spam', 'sp'], ['Trash', 'Papierkorb', 'tr']] as [$p, $n, $s]) {
                $d['folders'][$p] = ['name' => $n, 'special' => $s, 'messages' => []];
            }

            return $d;
        }

        return json_decode((string) file_get_contents($f), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $d */
    private function save(MailAccount $a, array $d): void
    {
        if (!is_dir($this->dir)) {
            mkdir($this->dir, 0700, true);
        }
        file_put_contents($this->file($a), json_encode($d, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }

    private function file(MailAccount $a): string { return $this->dir.'/'.$a->getId().'.json'; }

    /**
     * Für die Beispieldaten: eine Nachricht direkt ablegen.
     *
     * @param array<string, mixed> $m
     */
    public function put(MailAccount $a, string $folder, array $m): void
    {
        $d = $this->load($a);
        $m['uid'] = $d['next']++;
        $d['folders'][$folder]['messages'][] = $m;
        $this->save($a, $d);
    }

    public function reset(MailAccount $a): void { @unlink($this->file($a)); }

    public function test(MailAccount $a): ?string { return null; }

    public function folders(MailAccount $a): array
    {
        $out = [];
        foreach ($this->load($a)['folders'] as $path => $f) {
            $out[] = ['path' => (string) $path, 'name' => $f['name'], 'parent' => str_contains((string) $path, '/') ? substr((string) $path, 0, (int) strrpos((string) $path, '/')) : '', 'special' => $f['special'],
                'unread' => \count(array_filter($f['messages'], static fn ($m) => !$m['seen'])), 'total' => \count($f['messages'])];
        }

        return $out;
    }

    public function list(MailAccount $a, string $folder, int $page, int $perPage, string $filter, string $query): array
    {
        $msgs = $this->load($a)['folders'][$folder]['messages'] ?? [];
        usort($msgs, static fn ($x, $y) => strcmp($y['date'], $x['date']));
        $q = mb_strtolower($query);
        $msgs = array_values(array_filter($msgs, static fn ($m) => ('unread' !== $filter || !$m['seen']) && ('att' !== $filter || [] !== $m['attachments'])
            && ('' === $q || str_contains(mb_strtolower($m['from'].' '.$m['fromAddr'].' '.implode(' ', array_column([...$m['to'], ...($m['cc'] ?? [])], 'addr')).' '.$m['subject'].' '.$m['text']), $q))));
        $items = array_map(static fn ($m) => self::summary($m), \array_slice($msgs, ($page - 1) * $perPage, $perPage));

        return ['items' => $items, 'total' => \count($msgs)];
    }

    /**
     * @param array<string, mixed> $m
     *
     * @return array<string, mixed>
     */
    private static function summary(array $m): array
    {
        return [
            'uid' => $m['uid'], 'from' => $m['from'], 'fromAddr' => $m['fromAddr'], 'to' => $m['to'], 'cc' => $m['cc'] ?? [], 'subject' => $m['subject'], 'date' => $m['date'],
            'seen' => $m['seen'], 'att' => [] !== $m['attachments'], 'messageId' => $m['messageId'], 'inReplyTo' => $m['inReplyTo'] ?? '', 'references' => $m['references'] ?? [],
            'preview' => mb_substr(trim((string) preg_replace('/\s+/', ' ', $m['text'])), 0, 120),
        ];
    }

    public function message(MailAccount $a, string $folder, int $uid, bool $markSeen): ?array
    {
        $d = $this->load($a);
        foreach ($d['folders'][$folder]['messages'] ?? [] as $i => $m) {
            if ($m['uid'] === $uid) {
                if ($markSeen && !$m['seen']) {
                    $d['folders'][$folder]['messages'][$i]['seen'] = true;
                    $this->save($a, $d);
                }

                return self::summary($m) + ['seen' => true, 'html' => $m['html'], 'text' => $m['text'],
                    'attachments' => array_map(static fn ($x, $k) => ['index' => $k, 'name' => $x['name'], 'size' => \strlen(base64_decode($x['data'])), 'mime' => $x['mime'], 'inline' => false, 'cid' => ''], $m['attachments'], array_keys($m['attachments']))];
            }
        }

        return null;
    }

    public function attachment(MailAccount $a, string $folder, int $uid, int $index): ?array
    {
        foreach ($this->load($a)['folders'][$folder]['messages'] ?? [] as $m) {
            if ($m['uid'] === $uid && isset($m['attachments'][$index])) {
                $x = $m['attachments'][$index];

                return ['name' => $x['name'], 'mime' => $x['mime'], 'data' => (string) base64_decode($x['data'])];
            }
        }

        return null;
    }

    public function setSeen(MailAccount $a, string $folder, array $uids, bool $seen): void
    {
        $d = $this->load($a);
        foreach ($d['folders'][$folder]['messages'] ?? [] as $i => $m) {
            if (\in_array($m['uid'], $uids, true)) {
                $d['folders'][$folder]['messages'][$i]['seen'] = $seen;
            }
        }
        $this->save($a, $d);
    }

    public function move(MailAccount $a, string $folder, array $uids, string $target): array
    {
        $d = $this->load($a);
        $keep = [];
        $new = [];
        foreach ($d['folders'][$folder]['messages'] ?? [] as $m) {
            if (\in_array($m['uid'], $uids, true) && isset($d['folders'][$target])) {
                $m['uid'] = $d['next']++;
                $new[] = $m['uid'];
                $d['folders'][$target]['messages'][] = $m;
            } else {
                $keep[] = $m;
            }
        }
        $d['folders'][$folder]['messages'] = $keep;
        $this->save($a, $d);

        return $new;
    }

    public function delete(MailAccount $a, string $folder, array $uids): void
    {
        $d = $this->load($a);
        $d['folders'][$folder]['messages'] = array_values(array_filter($d['folders'][$folder]['messages'] ?? [], static fn ($m) => !\in_array($m['uid'], $uids, true)));
        $this->save($a, $d);
    }

    public function append(MailAccount $a, string $folder, string $raw, bool $seen): void
    {
        // Rohe Mail mit dem Parser von webklex zerlegen (wie bei echten Postfächern)
        $m = \Webklex\PHPIMAP\Message::fromString($raw);
        $addr = static fn ($list) => array_map(static fn ($x) => ['name' => Mime::decode((string) ($x->personal ?? '')), 'addr' => mb_strtolower((string) ($x->mail ?? ''))], $list ? $list->all() : []);
        $from = $addr($m->getFrom())[0] ?? ['name' => '', 'addr' => ''];
        $refs = trim((string) $m->getReferences());
        $atts = [];
        foreach ($m->getAttachments() as $att) {
            $atts[] = ['name' => Mime::decode((string) $att->name), 'mime' => (string) $att->getMimeType(), 'data' => base64_encode((string) $att->content)];
        }
        $this->put($a, $folder, [
            'from' => $from['name'] ?: $from['addr'], 'fromAddr' => $from['addr'], 'to' => $addr($m->getTo()), 'cc' => $addr($m->getCc()),
            'subject' => Mime::decode((string) $m->getSubject()), 'date' => date(DATE_ATOM), 'seen' => $seen, 'messageId' => trim((string) $m->getMessageId(), '<> '),
            'inReplyTo' => trim((string) $m->getInReplyTo(), '<> '), 'references' => '' === $refs ? [] : array_map(static fn ($r) => trim($r, '<> '), preg_split('/\s+/', $refs) ?: []),
            'html' => $m->hasHTMLBody() ? $m->getHTMLBody() : '', 'text' => trim($m->hasTextBody() ? $m->getTextBody() : ''), 'attachments' => $atts,
        ]);
    }

    public function createFolder(MailAccount $a, string $path): void
    {
        $d = $this->load($a);
        $d['folders'][$path] ??= ['name' => basename($path), 'special' => '', 'messages' => []];
        $this->save($a, $d);
    }

    public function renameFolder(MailAccount $a, string $path, string $newPath): void
    {
        $d = $this->load($a);
        $new = [];
        foreach ($d['folders'] as $p => $f) {
            if ($p === $path || str_starts_with((string) $p, $path.'/')) {
                $np = $newPath.substr((string) $p, \strlen($path));
                $f['name'] = basename($np);
                $new[$np] = $f;
            } else {
                $new[$p] = $f;
            }
        }
        $d['folders'] = $new;
        $this->save($a, $d);
    }

    public function deleteFolder(MailAccount $a, string $path): void
    {
        $d = $this->load($a);
        foreach (array_keys($d['folders']) as $p) {
            if ($p === $path || str_starts_with((string) $p, $path.'/')) {
                unset($d['folders'][$p]);
            }
        }
        $this->save($a, $d);
    }

    public function findBySubject(MailAccount $a, string $folder, string $subject): array
    {
        $n = Threads::normSubject($subject);

        return array_values(array_map(static fn ($m) => self::summary($m), array_filter($this->load($a)['folders'][$folder]['messages'] ?? [], static fn ($m) => Threads::normSubject($m['subject']) === $n)));
    }

    public function unreadInbox(MailAccount $a): int
    {
        return \count(array_filter($this->load($a)['folders']['INBOX']['messages'] ?? [], static fn ($m) => !$m['seen']));
    }

    public function inboxSince(MailAccount $a, ?int $uid): array
    {
        $msgs = $this->load($a)['folders']['INBOX']['messages'] ?? [];
        $max = array_reduce($msgs, static fn ($c, $m) => max($c, (int) $m['uid']), 0);
        if (null === $uid) {
            return ['items' => [], 'max' => $max];
        }

        return ['items' => array_values(array_map(static fn ($m) => self::summary($m), array_filter($msgs, static fn ($m) => (int) $m['uid'] > $uid))), 'max' => max($max, $uid)];
    }

    /** Hilfsweg für den Versand im Beispielpostfach: die Mail landet unter Gesendet. */
    public function deliver(MailAccount $a, Email $email): void
    {
        $this->append($a, 'Sent', $email->toString(), true);
    }
}
