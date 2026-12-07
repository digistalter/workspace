<?php

declare(strict_types=1);

namespace App\Mail;

/** Fasst Nachrichten zu Unterhaltungen zusammen: über Verweise (References, In-Reply-To), sonst über den Betreff. */
final class Threads
{
    public static function normSubject(string $s): string
    {
        $s = trim($s);
        while (preg_match('/^(re|aw|wg|fw|fwd|antw)\s*(\[\d+\])?\s*:\s*/i', $s)) {
            $s = (string) preg_replace('/^(re|aw|wg|fw|fwd|antw)\s*(\[\d+\])?\s*:\s*/i', '', $s);
        }

        return mb_strtolower(trim($s));
    }

    /** @param array<string, mixed> $m */
    public static function key(array $m): string
    {
        $refs = $m['references'] ?? [];
        $root = $refs[0] ?? ($m['inReplyTo'] ?? '') ?: ($m['messageId'] ?? '');
        $subject = self::normSubject((string) ($m['subject'] ?? ''));

        return substr(hash('sha256', '' !== $subject ? 's:'.$subject : 'r:'.$root), 0, 32);
    }

    /**
     * @param list<array<string, mixed>> $items neueste zuerst
     *
     * @return list<array<string, mixed>> je Unterhaltung die neueste Nachricht mit count, unread, uids
     */
    public static function group(array $items): array
    {
        $groups = [];
        foreach ($items as $m) {
            $k = self::key($m);
            if (!isset($groups[$k])) {
                $groups[$k] = $m + ['thread' => $k, 'count' => 0, 'unreadCount' => 0, 'uids' => [], 'senders' => []];
            }
            ++$groups[$k]['count'];
            $groups[$k]['uids'][] = $m['uid'];
            if (!$m['seen']) {
                ++$groups[$k]['unreadCount'];
            }
            $groups[$k]['att'] = $groups[$k]['att'] || $m['att'];
        }

        return array_values(array_map(static function (array $g) {
            $g['seen'] = 0 === $g['unreadCount'];

            return $g;
        }, $groups));
    }
}
