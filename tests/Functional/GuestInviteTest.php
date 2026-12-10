<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Calendar\GuestInvites;
use App\Entity\Event;
use App\Entity\EventGuest;
use App\Entity\MailAccount;
use App\Entity\Member;
use App\Mail\DemoGateway;

final class GuestInviteTest extends WorkspaceTestCase
{
    private function setUpAnna(): array
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $a = new MailAccount($anna, MailAccount::PROTECTED, 'Büro', 'anna@firma.example', 'Anna Test');
        $a->setServer('demo', 993, 'ssl', 'demo', 465, 'ssl', 'anna@firma.example');
        $this->em()->persist($a);
        $this->em()->flush();
        static::getContainer()->get(DemoGateway::class)->reset($a);
        $this->client->loginUser($anna);

        return [$anna, $a];
    }

    /** @return list<array<string, mixed>> */
    private function sent(MailAccount $a): array
    {
        $out = [];
        $list = $this->api('GET', '/api/mail/'.$a->getId().'/list?folder=Sent');
        foreach ($list['threads'] as $t) {
            foreach ($this->api('GET', '/api/mail/'.$a->getId().'/thread?folder=Sent&uids='.implode(',', $t['uids']))['messages'] as $m) {
                $out[] = $m;
            }
        }

        return $out;
    }

    private function ics(MailAccount $a, array $m): string
    {
        $att = array_values(array_filter($m['attachments'], static fn ($x) => str_ends_with($x['name'], '.ics')))[0];
        $this->client->request('GET', '/api/mail/'.$a->getId().'/attachment?folder=Sent&uid='.$m['uid'].'&index='.$att['index']);

        return (string) $this->client->getResponse()->getContent();
    }

    public function testInviteAnswerChangeAndCancel(): void
    {
        [, $a] = $this->setUpAnna();
        $day = (new \DateTimeImmutable('monday next week'))->format('Y-m-d');
        $r = $this->api('POST', '/api/events', ['kind' => 'event', 'title' => 'Abnahme Webseite', 'start' => $day.'T10:00', 'end' => $day.'T11:00', 'location' => 'Möller Bau',
            'guests' => [['email' => 'T.Moeller@moeller.example', 'name' => 'Thomas Möller'], ['email' => 'kein-adresse']], 'guestAccount' => $a->getId()]);
        self::assertNull($r['warning']);
        $sent = $this->sent($a);
        self::assertCount(1, $sent);
        self::assertSame('Einladung: Abnahme Webseite', $sent[0]['subject']);
        self::assertSame('t.moeller@moeller.example', $sent[0]['to'][0]['addr']);
        $ics = $this->ics($a, $sent[0]);
        self::assertStringContainsString('METHOD:REQUEST', $ics);
        self::assertStringContainsString('LOCATION:Möller Bau', $ics);
        self::assertStringContainsString('mailto:t.moeller@moeller.example', $ics);
        self::assertMatchesRegularExpression('~/antwort/([a-f0-9]{32})\?s(=|&#61;)yes~', $sent[0]['html']);
        preg_match('#/antwort/([a-f0-9]{32})#', $sent[0]['html'], $m);

        // Aufruf des Links speichert noch nichts, erst der Klick
        $this->client->request('GET', '/antwort/'.$m[1].'?s=yes');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h2', 'Abnahme Webseite');
        $id = $r['id'];
        $ev = fn () => array_values(array_filter($this->api('GET', '/api/calendar?from='.$day.'&to='.(new \DateTimeImmutable($day))->modify('+7 days')->format('Y-m-d'))['events'], static fn ($e) => $e['id'] === $id))[0];
        self::assertSame('open', $ev()['guests'][0]['status']);
        $crawler = $this->client->request('GET', '/antwort/'.$m[1]);
        $this->client->submit($crawler->selectButton('Zusagen')->form(), ['status' => 'yes']);
        self::assertSelectorTextContains('.gnote', 'Zugesagt');
        self::assertSame('yes', $ev()['guests'][0]['status']);

        // Neue Uhrzeit: Antwort wieder offen, aktualisierte Einladung (SEQUENCE 1)
        $this->api('PATCH', '/api/events/'.$id, ['start' => $day.'T14:00', 'end' => $day.'T15:00']);
        self::assertSame('open', $ev()['guests'][0]['status']);
        $upd = array_values(array_filter($this->sent($a), static fn ($x) => str_starts_with($x['subject'], 'Geändert')));
        self::assertCount(1, $upd);
        self::assertStringContainsString('SEQUENCE:1', $this->ics($a, $upd[0]));

        // Antwort aus einem Kalenderprogramm (METHOD:REPLY)
        /** @var Event $entity */
        $entity = $this->em()->find(Event::class, $id);
        $reply = "BEGIN:VCALENDAR\r\nMETHOD:REPLY\r\nBEGIN:VEVENT\r\nUID:".$entity->getIcalUid()."\r\nATTENDEE;PARTSTAT=TENTATIVE;CN=Thomas\r\n :mailto:t.moeller@moeller.example\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        self::assertSame(1, static::getContainer()->get(GuestInvites::class)->applyReply($entity, $reply));
        $this->em()->flush();
        self::assertSame('maybe', $ev()['guests'][0]['status']);

        // Gast entfernen: Absage an ihn
        $this->api('PATCH', '/api/events/'.$id, ['guests' => []]);
        self::assertSame([], $ev()['guests']);
        self::assertCount(1, array_filter($this->sent($a), static fn ($x) => str_starts_with($x['subject'], 'Abgesagt')));
        $this->client->request('GET', '/antwort/'.$m[1]);
        self::assertResponseStatusCodeSame(410);
    }

    public function testRepliesFromMailClientsAreReadFromInbox(): void
    {
        [, $a] = $this->setUpAnna();
        $day = (new \DateTimeImmutable('monday next week'))->format('Y-m-d');
        $id = $this->api('POST', '/api/events', ['kind' => 'event', 'title' => 'Planung Ä', 'start' => $day.'T10:00', 'end' => $day.'T11:00', 'guests' => [['email' => 'gast@example.de']]])['id'];
        /** @var Event $entity */
        $entity = $this->em()->find(Event::class, $id);
        // Wie Outlook: Kalenderteil ohne Dateinamen, Betreff anders als der Titel, Adresse in Großbuchstaben
        $ics = "BEGIN:VCALENDAR\r\nMETHOD:REPLY\r\nBEGIN:VEVENT\r\nUID:".$entity->getIcalUid()."\r\nSEQUENCE:0\r\nATTENDEE;PARTSTAT=ACCEPTED;CN=Gast:MAILTO:Gast@Example.de\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $gw = static::getContainer()->get(DemoGateway::class);
        @unlink(static::getContainer()->getParameter('kernel.cache_dir').'/guest-replies.json');
        $gw->put($a, 'INBOX', ['from' => 'Gast', 'fromAddr' => 'gast@example.de', 'to' => [], 'subject' => 'Angenommen: Planung', 'date' => (new \DateTimeImmutable('+1 minute'))->format(DATE_ATOM), 'seen' => false, 'messageId' => 'r1@x', 'text' => '', 'html' => '',
            'attachments' => [['name' => '', 'mime' => 'text/calendar', 'data' => base64_encode($ics)]]]);
        $invites = static::getContainer()->get(GuestInvites::class);
        self::assertSame(1, $invites->processReplies());
        $status = fn () => array_values(array_filter($this->api('GET', '/api/calendar?from='.$day.'&to='.(new \DateTimeImmutable($day))->modify('+7 days')->format('Y-m-d'))['events'], static fn ($e) => $e['id'] === $id))[0]['guests'][0]['status'];
        self::assertSame('yes', $status());
        // Schon gelesene Mails werden nicht noch einmal ausgewertet
        self::assertSame(0, $invites->processReplies());
    }

    public function testDeletingCancelsForGuests(): void
    {
        [, $a] = $this->setUpAnna();
        $day = (new \DateTimeImmutable('monday next week'))->format('Y-m-d');
        $id = $this->api('POST', '/api/events', ['kind' => 'event', 'title' => 'Workshop', 'start' => $day.'T10:00', 'end' => $day.'T11:00', 'guests' => [['email' => 'gast@example.de']]])['id'];
        $this->api('DELETE', '/api/events/'.$id);
        $subjects = array_column($this->sent($a), 'subject');
        sort($subjects);
        self::assertSame(['Abgesagt: Workshop', 'Einladung: Workshop'], $subjects);
        self::assertSame(0, $this->em()->getRepository(EventGuest::class)->count([]));
    }

    public function testNeedsOwnMailAccount(): void
    {
        $this->client->loginUser($this->member('ben'));
        $day = (new \DateTimeImmutable('monday next week'))->format('Y-m-d');
        $r = $this->api('POST', '/api/events', ['kind' => 'event', 'title' => 'X', 'start' => $day.'T10:00', 'end' => $day.'T11:00', 'guests' => [['email' => 'gast@example.de']]]);
        self::assertStringContainsString('eigenes E-Mail-Konto', (string) $r['warning']);
    }
}
