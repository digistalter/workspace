<?php

declare(strict_types=1);

namespace App\Calendar;

use App\Entity\Event;
use App\Entity\EventGuest;
use App\Entity\MailAccount;
use App\Entity\Member;
use App\Mail\MailService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Gäste per E-Mail einladen: Einladung mit iCalendar-Anhang (wird in Outlook, Gmail, Apple Kalender erkannt)
 * und Antwort-Links. Antworten kommen über die Links oder als Antwort aus dem Kalenderprogramm ins Postfach.
 */
final class GuestInvites
{
    private const MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
    private const DAYS = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MailService $mail,
        #[\Symfony\Component\DependencyInjection\Attribute\Autowire('%kernel.cache_dir%')] private readonly string $varDir = '',
    ) {}

    /** @return list<EventGuest> */
    public function guests(Event $ev): array
    {
        return $this->em->getRepository(EventGuest::class)->findBy(['event' => $ev], ['id' => 'ASC']);
    }

    /**
     * Konten, von denen eine Person einladen kann (eigene und vom Admin eingerichtete, keine gemeinsamen)
     *
     * @return list<MailAccount>
     */
    public function accounts(Member $m): array
    {
        return array_values(array_filter($this->mail->accounts($m), static fn (MailAccount $a) => !$a->isShared()));
    }

    /**
     * Gästeliste setzen und Mails verschicken: neue bekommen die Einladung, entfernte eine Absage,
     * bei geänderter Zeit oder geändertem Ort bekommen alle eine aktualisierte Einladung.
     *
     * @param list<array{email: string, name?: string}>|null $wanted null = Gäste unverändert lassen
     *
     * @return string|null Fehlermeldung, wenn Mails nicht rausgingen
     */
    public function sync(Event $ev, ?array $wanted, bool $changed, string $baseUrl): ?string
    {
        $current = $this->guests($ev);
        $byMail = [];
        foreach ($current as $g) {
            $byMail[$g->getEmail()] = $g;
        }
        $new = [];
        $removed = [];
        if (null !== $wanted) {
            $keep = [];
            foreach ($wanted as $w) {
                $addr = mb_strtolower(trim((string) $w['email']));
                if (!filter_var($addr, FILTER_VALIDATE_EMAIL) || isset($keep[$addr])) {
                    continue;
                }
                $keep[$addr] = true;
                if (isset($byMail[$addr])) {
                    if (isset($w['name']) && '' !== trim((string) $w['name'])) {
                        $byMail[$addr]->setName((string) $w['name']);
                    }
                    continue;
                }
                $g = new EventGuest($ev, $addr, (string) ($w['name'] ?? ''), bin2hex(random_bytes(16)));
                $this->em->persist($g);
                $new[] = $g;
            }
            foreach ($current as $g) {
                if (!isset($keep[$g->getEmail()])) {
                    $removed[] = $g;
                }
            }
        }
        $all = array_values(array_filter([...$current, ...$new], static fn (EventGuest $g) => !\in_array($g, $removed, true)));
        if (!$all && !$removed) {
            $this->em->flush();

            return null;
        }
        $account = $this->sender($ev);
        if (null === $account) {
            $this->em->flush();

            return 'Für Einladungen an Gäste brauchst du ein eigenes E-Mail-Konto im Workspace.';
        }
        if ($changed && $current) {
            $ev->bumpSequence();
            foreach ($current as $g) {
                if (!\in_array($g, $removed, true)) {
                    $g->reset();
                }
            }
        }
        $this->em->flush();
        $errors = 0;
        $toSend = $changed ? $all : $new;
        foreach ($toSend as $g) {
            $errors += $this->sendTo($ev, $account, $g, 'REQUEST', $baseUrl) ? 0 : 1;
        }
        foreach ($removed as $g) {
            $errors += $this->sendTo($ev, $account, $g, 'CANCEL', $baseUrl) ? 0 : 1;
            $this->em->remove($g);
        }
        $this->em->flush();

        return $errors ? 'Nicht alle Einladungen ließen sich senden. Sie liegen im Postausgang und werden erneut versucht.' : null;
    }

    /** Termin ganz abgesagt oder gelöscht: alle Gäste bekommen eine Absage */
    public function cancelAll(Event $ev, string $baseUrl): void
    {
        $account = $this->sender($ev);
        if (null === $account) {
            return;
        }
        $ev->bumpSequence();
        foreach ($this->guests($ev) as $g) {
            $this->sendTo($ev, $account, $g, 'CANCEL', $baseUrl);
        }
        $this->em->flush();
    }

    /** Terminlink gebucht: Bestätigung mit Kalenderdatei und Link zum Absagen */
    public function confirmBooking(Event $ev, EventGuest $g, string $introHtml, string $baseUrl): bool
    {
        $account = $this->sender($ev);
        if (null === $account) {
            $this->em->flush();

            return false;
        }
        $token = bin2hex(random_bytes(16));
        $g->newToken($token);
        $this->em->flush();
        $e = static fn (string $s) => htmlspecialchars($s, ENT_QUOTES);
        $html = $introHtml.'<p><a href="'.$e($baseUrl.'/antwort/'.$token.'?s=no').'" style="color:#77746b">Termin absagen</a></p>';
        try {
            return $this->mail->send($account, $ev->getOwner(), [
                'to' => [$g->line()], 'cc' => [], 'bcc' => [], 'subject' => 'Gebucht: '.$ev->getTitle(), 'html' => $html,
                'extra' => [['name' => 'einladung.ics', 'mime' => 'text/calendar; method=REQUEST; charset=UTF-8', 'data' => $this->ics($ev, $account, 'REQUEST', $g)]],
            ])['sent'];
        } catch (\Throwable) {
            return false;
        }
    }

    /** Hinweis an die Person, der der Termin gehört (an ihr eigenes Postfach) */
    public function notifyOwner(Event $ev, string $subject, string $text, string $baseUrl): bool
    {
        $account = $this->sender($ev);
        if (null === $account) {
            return false;
        }
        $e = static fn (string $s) => htmlspecialchars($s, ENT_QUOTES);
        $html = '<p>'.$e($text).'</p><p><b>'.$e($ev->getTitle()).'</b><br>'.$e($this->when($ev)).('' !== $ev->getLocation() ? '<br>'.$e($ev->getLocation()) : '').'</p>'
            .('' !== $ev->getNote() ? '<p>'.nl2br($e($ev->getNote())).'</p>' : '').'<p><a href="'.$e($baseUrl.'/kalender').'">Im Kalender ansehen</a></p>';
        try {
            return $this->mail->send($account, $ev->getOwner(), ['to' => [$account->getAddress()], 'cc' => [], 'bcc' => [], 'subject' => $subject.': '.$ev->getTitle(), 'html' => $html])['sent'];
        } catch (\Throwable) {
            return false;
        }
    }

    private function sender(Event $ev): ?MailAccount
    {
        $a = $ev->getGuestAccount();
        if (null !== $a && $this->mail->canUse($ev->getOwner(), $a) && !$a->isShared()) {
            return $a;
        }
        $a = $this->accounts($ev->getOwner())[0] ?? null;
        $ev->setGuestAccount($a);

        return $a;
    }

    private function sendTo(Event $ev, MailAccount $account, EventGuest $g, string $method, string $baseUrl): bool
    {
        try {
            return $this->trySend($ev, $account, $g, $method, $baseUrl);
        } catch (\Throwable) {
            return false;
        }
    }

    private function trySend(Event $ev, MailAccount $account, EventGuest $g, string $method, string $baseUrl): bool
    {
        $token = bin2hex(random_bytes(16));
        $g->newToken($token);
        $this->em->flush();
        $owner = $ev->getOwner()->getName();
        $when = $this->when($ev);
        $e = static fn (string $s) => htmlspecialchars($s, ENT_QUOTES);
        if ('CANCEL' === $method) {
            $subject = 'Abgesagt: '.$ev->getTitle();
            $html = '<p>'.$e($owner).' hat den Termin abgesagt.</p><p><b>'.$e($ev->getTitle()).'</b><br>'.$e($when).'</p>';
        } else {
            $subject = ($ev->getSequence() > 0 ? 'Geändert: ' : 'Einladung: ').$ev->getTitle();
            $link = static fn (string $s, string $label) => '<a href="'.$e($baseUrl.'/antwort/'.$token.'?s='.$s).'" style="display:inline-block;padding:8px 16px;margin:0 6px 6px 0;border-radius:8px;border:1px solid #d6d4cf;color:#1b1b1a;text-decoration:none">'.$label.'</a>';
            $html = '<p>'.$e($owner).($ev->getSequence() > 0 ? ' hat den Termin geändert.' : ' lädt zu einem Termin ein.').'</p>'
                .'<p><b>'.$e($ev->getTitle()).'</b><br>'.$e($when).('' !== $ev->getLocation() ? '<br>'.$e($ev->getLocation()) : '').'</p>'
                .'<p>'.$link('yes', 'Zusagen').$link('maybe', 'Vielleicht').$link('no', 'Absagen').'</p>';
        }
        $res = $this->mail->send($account, $ev->getOwner(), [
            'to' => [$g->line()], 'cc' => [], 'bcc' => [], 'subject' => $subject, 'html' => $html,
            'extra' => [['name' => 'einladung.ics', 'mime' => 'text/calendar; method='.$method.'; charset=UTF-8', 'data' => $this->ics($ev, $account, $method, $g)]],
        ]);

        return $res['sent'];
    }

    /** „Freitag, 4. Dezember 2026, 14:00–15:00 Uhr“; bei Serien mit Hinweis */
    public function when(Event $ev): string
    {
        $s = $ev->getStartsAt();
        $d = self::DAYS[(int) $s->format('N') - 1].', '.$s->format('j').'. '.self::MONTHS[(int) $s->format('n') - 1].' '.$s->format('Y');
        $t = $ev->isAllDay() ? ', ganztägig' : ', '.$s->format('H:i').'–'.$ev->getEndsAt()->format('H:i').' Uhr';
        $rep = ['daily' => 'täglich', 'weekly' => 'jede Woche', 'biweekly' => 'alle 2 Wochen', 'monthly' => 'jeden Monat', 'yearly' => 'jedes Jahr'][$ev->getRepeat()] ?? '';

        return $d.$t.('' !== $rep ? ' ('.$rep.')' : '');
    }

    /** iCalendar-Datei (RFC 5545) für Einladung, Änderung oder Absage */
    public function ics(Event $ev, MailAccount $from, string $method, ?EventGuest $only = null): string
    {
        $utc = static fn (\DateTimeImmutable $d) => $d->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
        $txt = static fn (string $s) => str_replace(["\\", ';', ',', "\r\n", "\n"], ['\\\\', '\;', '\,', '\n', '\n'], $s);
        $cn = static fn (string $s) => '"'.str_replace('"', "'", $s).'"';
        $partstat = ['open' => 'NEEDS-ACTION', 'yes' => 'ACCEPTED', 'maybe' => 'TENTATIVE', 'no' => 'DECLINED'];
        $l = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Workspace//Kalender//DE', 'CALSCALE:GREGORIAN', 'METHOD:'.$method, 'BEGIN:VEVENT',
            'UID:'.$ev->getIcalUid(), 'SEQUENCE:'.$ev->getSequence(), 'DTSTAMP:'.$utc(new \DateTimeImmutable())];
        if ($ev->isAllDay()) {
            $l[] = 'DTSTART;VALUE=DATE:'.$ev->getStartsAt()->format('Ymd');
            $l[] = 'DTEND;VALUE=DATE:'.$ev->getEndsAt()->setTime(0, 0)->modify('+1 day')->format('Ymd');
        } else {
            $l[] = 'DTSTART:'.$utc($ev->getStartsAt());
            $l[] = 'DTEND:'.$utc($ev->getEndsAt());
        }
        $l[] = 'SUMMARY:'.$txt($ev->getTitle());
        if ('' !== $ev->getLocation()) {
            $l[] = 'LOCATION:'.$txt($ev->getLocation());
        }
        $rule = ['daily' => 'FREQ=DAILY', 'weekly' => 'FREQ=WEEKLY', 'biweekly' => 'FREQ=WEEKLY;INTERVAL=2', 'monthly' => 'FREQ=MONTHLY', 'yearly' => 'FREQ=YEARLY'][$ev->getRepeat()] ?? null;
        if (null !== $rule) {
            $until = $ev->getRepeatUntil();
            $l[] = 'RRULE:'.$rule.(null !== $until ? ';UNTIL='.($ev->isAllDay() ? $until->format('Ymd') : $utc($until->setTime(23, 59, 59))) : '');
            foreach ($ev->getExdates() as $x) {
                $ex = new \DateTimeImmutable($x.' '.$ev->getStartsAt()->format('H:i:s'));
                $l[] = $ev->isAllDay() ? 'EXDATE;VALUE=DATE:'.$ex->format('Ymd') : 'EXDATE:'.$utc($ex);
            }
        }
        $l[] = 'ORGANIZER;CN='.$cn($ev->getOwner()->getName()).':mailto:'.$from->getAddress();
        foreach ($this->guests($ev) as $g) {
            if (null !== $only && $g !== $only && 'CANCEL' === $method) {
                continue;
            }
            $l[] = 'ATTENDEE;CN='.$cn($g->getName() ?: $g->getEmail()).';ROLE=REQ-PARTICIPANT;PARTSTAT='.$partstat[$g->getStatus()].';RSVP=TRUE:mailto:'.$g->getEmail();
        }
        if ($ev->isFree()) {
            $l[] = 'TRANSP:TRANSPARENT';
        }
        $l[] = 'STATUS:'.('CANCEL' === $method ? 'CANCELLED' : 'CONFIRMED');
        $l[] = 'END:VEVENT';
        $l[] = 'END:VCALENDAR';

        return implode("\r\n", array_map(self::fold(...), $l))."\r\n";
    }

    /** Zeilen nach 75 Bytes umbrechen (Fortsetzung beginnt mit Leerzeichen), ohne UTF-8-Zeichen zu zerteilen */
    private static function fold(string $line): string
    {
        $out = '';
        $cur = '';
        foreach (mb_str_split($line) as $ch) {
            if (\strlen($cur) + \strlen($ch) > ('' === $out ? 75 : 74)) {
                $out .= ('' === $out ? '' : "\r\n ").$cur;
                $cur = '';
            }
            $cur .= $ch;
        }

        return $out.('' === $out ? '' : "\r\n ").$cur;
    }

    /**
     * Antworten aus Kalenderprogrammen (METHOD:REPLY) im Posteingang der Absenderkonten auswerten.
     * Je Konto werden nur Mails geöffnet, die seit dem letzten Lauf neu sind (beim ersten Mal die letzten 40);
     * zugeordnet wird über die UID im Kalenderteil, nicht über den Betreff.
     */
    public function processReplies(?float $until = null): int
    {
        $accounts = $this->em->createQuery('SELECT DISTINCT IDENTITY(e.guestAccount) FROM '.Event::class.' e JOIN '.EventGuest::class.' g WITH g.event = e WHERE e.cancelledAt IS NULL AND e.guestAccount IS NOT NULL AND (e.endsAt >= :since OR e.recurrence <> :none)')
            ->setParameters(['since' => new \DateTimeImmutable('-1 day'), 'none' => ''])->getSingleColumnResult();
        $seen = $this->replyState();
        $n = 0;
        foreach ($accounts as $id) {
            if (null !== $until && microtime(true) > $until) {
                break;
            }
            $a = $this->em->find(MailAccount::class, (int) $id);
            if (null === $a) {
                continue;
            }
            $last = (int) ($seen[$a->getId()] ?? 0);
            try {
                $g = $this->mail->gateway($a);
                $items = $g->list($a, 'INBOX', 1, 40, 'all', '')['items'];
                // Neu nummeriertes Postfach (andere UIDVALIDITY): alles Sichtbare prüfen
                if ($items && max(array_map(static fn ($i) => (int) $i['uid'], $items)) < $last) {
                    $last = 0;
                }
                $max = $last;
                // Älteste zuerst, damit spätere Antworten frühere überschreiben
                foreach (array_reverse($items) as $item) {
                    $uid = (int) $item['uid'];
                    $max = max($max, $uid);
                    if ($uid <= $last) {
                        continue;
                    }
                    $msg = $g->message($a, 'INBOX', $uid, false);
                    foreach ($msg['attachments'] ?? [] as $att) {
                        $kind = strtolower(($att['mime'] ?? '').' '.($att['name'] ?? ''));
                        if (!str_contains($kind, 'calendar') && !str_contains($kind, '.ics')) {
                            continue;
                        }
                        $data = (string) ($g->attachment($a, 'INBOX', $uid, (int) $att['index'])['data'] ?? '');
                        $ev = $this->eventFor($data);
                        if (null !== $ev && $ev->getGuestAccount() === $a) {
                            $n += $this->applyReply($ev, $data, isset($item['date']) ? new \DateTimeImmutable((string) $item['date']) : null);
                        }
                    }
                }
                $seen[$a->getId()] = $max;
            } catch (\Throwable) {
                continue;
            }
        }
        $this->em->flush();
        $this->saveReplyState($seen);

        return $n;
    }

    /** Termin zur UID einer REPLY-Datei */
    private function eventFor(string $ics): ?Event
    {
        $ics = (string) preg_replace("/\r?\n[ \t]/", '', $ics);
        if (!preg_match('/^METHOD:REPLY/mi', $ics) || !preg_match('/^UID:(.+)$/mi', $ics, $u)) {
            return null;
        }

        return $this->em->getRepository(Event::class)->findOneBy(['icalUid' => trim($u[1])]);
    }

    /**
     * Eine REPLY-Datei anwenden; liefert die Zahl geänderter Antworten.
     * Antworten auf eine ältere Fassung des Termins und Antworten, die älter sind als die letzte, zählen nicht.
     */
    public function applyReply(Event $ev, string $ics, ?\DateTimeImmutable $at = null): int
    {
        $ics = (string) preg_replace("/\r?\n[ \t]/", '', $ics);
        if (!preg_match('/^METHOD:REPLY/mi', $ics) || !preg_match('/^UID:(.+)$/mi', $ics, $u) || trim($u[1]) !== $ev->getIcalUid()) {
            return 0;
        }
        if (preg_match('/^SEQUENCE:(\d+)/mi', $ics, $sq) && (int) $sq[1] < $ev->getSequence()) {
            return 0;
        }
        $map = ['ACCEPTED' => 'yes', 'TENTATIVE' => 'maybe', 'DECLINED' => 'no'];
        $n = 0;
        preg_match_all('/^ATTENDEE[^\r\n]*?PARTSTAT=([A-Za-z-]+)[^\r\n]*?:mailto:([^\s;]+)\s*$/mi', $ics, $mm, PREG_SET_ORDER);
        foreach ($mm as $m) {
            $g = $this->em->getRepository(EventGuest::class)->findOneBy(['event' => $ev, 'email' => mb_strtolower(trim($m[2]))]);
            $s = $map[strtoupper($m[1])] ?? null;
            if (null === $g || null === $s || $g->getStatus() === $s) {
                continue;
            }
            if (null !== $at && null !== $g->getRespondedAt() && $at <= $g->getRespondedAt()) {
                continue;
            }
            $g->respond($s);
            ++$n;
        }

        return $n;
    }

    /** @return array<int, int> zuletzt ausgewertete UID je Konto */
    private function replyState(): array
    {
        $f = $this->varDir.'/guest-replies.json';
        $d = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;

        return \is_array($d) ? $d : [];
    }

    /** @param array<int, int> $d */
    private function saveReplyState(array $d): void
    {
        @file_put_contents($this->varDir.'/guest-replies.json', json_encode($d));
    }
}
