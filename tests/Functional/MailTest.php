<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\MailAccount;
use App\Entity\Member;
use App\Entity\SharedAccess;
use App\Mail\DemoGateway;

final class MailTest extends WorkspaceTestCase
{
    private function account(?Member $owner, string $kind = MailAccount::PROTECTED, string $addr = 'anna@firma.example'): MailAccount
    {
        $a = new MailAccount($owner, $kind, 'Büro', $addr, 'Anna');
        $a->setServer('demo', 993, 'ssl', 'demo', 465, 'ssl', $addr);
        $em = $this->em();
        $em->persist($a);
        $em->flush();
        /** @var DemoGateway $g */
        $g = static::getContainer()->get(DemoGateway::class);
        $g->reset($a);

        return $a;
    }

    private function put(MailAccount $a, string $subject, string $html, string $from = 'kunde@example.de', array $x = []): void
    {
        static::getContainer()->get(DemoGateway::class)->put($a, $x['folder'] ?? 'INBOX', ['from' => 'Kunde', 'fromAddr' => $from, 'to' => [], 'cc' => [], 'subject' => $subject, 'date' => $x['date'] ?? date(DATE_ATOM),
            'seen' => false, 'messageId' => bin2hex(random_bytes(4)).'@example.de', 'inReplyTo' => '', 'references' => [], 'html' => $html, 'text' => strip_tags($html), 'attachments' => []]);
    }

    public function testAccountsAreStrictlySeparated(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $a = $this->account($anna);
        $this->client->loginUser($ben);
        self::assertSame([], $this->api('GET', '/api/mail/accounts'));
        $this->api('GET', '/api/mail/'.$a->getId().'/list');
        self::assertSame(404, $this->httpStatus());
        $this->client->loginUser($anna);
        self::assertCount(1, $this->api('GET', '/api/mail/accounts'));
    }

    public function testThreadsAndSanitizing(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $a = $this->account($anna);
        $this->put($a, 'Angebot', '<p>Hallo<script>alert(1)</script><img src="https://tracker.example/p.gif"></p>', x: ['date' => '2026-11-01T10:00:00+01:00']);
        $this->put($a, 'Re: Angebot', '<p>Noch eine Frage</p>', x: ['date' => '2026-11-02T10:00:00+01:00']);
        $this->client->loginUser($anna);
        $r = $this->api('GET', '/api/mail/'.$a->getId().'/list?folder=INBOX');
        self::assertCount(1, $r['threads']);
        self::assertSame(2, $r['threads'][0]['count']);
        $t = $this->api('GET', '/api/mail/'.$a->getId().'/thread?folder=INBOX&uids='.implode(',', $r['threads'][0]['uids']));
        self::assertCount(2, $t['messages']);
        self::assertStringNotContainsString('script', $t['messages'][0]['html']);
        self::assertStringNotContainsString('tracker.example', $t['messages'][0]['html']);
        self::assertSame(1, $t['blocked']);
        // Absender vertrauen: Bilder laden
        $this->api('POST', '/api/mail/trust', ['address' => 'kunde@example.de']);
        $t = $this->api('GET', '/api/mail/'.$a->getId().'/thread?folder=INBOX&uids='.implode(',', $r['threads'][0]['uids']));
        self::assertStringContainsString('tracker.example', $t['messages'][0]['html']);
    }

    public function testSendAndMove(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $a = $this->account($anna);
        $this->put($a, 'Hallo', 'Text');
        $this->client->loginUser($anna);
        $r = $this->api('POST', '/api/mail/'.$a->getId().'/send', ['to' => ['kunde@example.de'], 'subject' => 'Test', 'html' => '<p>Hallo</p>']);
        self::assertTrue($r['sent']);
        $this->api('POST', '/api/mail/'.$a->getId().'/send', ['to' => ['kein-adresse'], 'subject' => 'x', 'html' => '']);
        self::assertSame(422, $this->httpStatus());
        $sent = $this->api('GET', '/api/mail/'.$a->getId().'/list?folder=Sent');
        self::assertSame('Test', $sent['threads'][0]['subject']);
        $in = $this->api('GET', '/api/mail/'.$a->getId().'/list?folder=INBOX');
        $this->api('POST', '/api/mail/'.$a->getId().'/action', ['folder' => 'INBOX', 'uids' => $in['threads'][0]['uids'], 'action' => 'archive']);
        self::assertSame(0, $this->api('GET', '/api/mail/'.$a->getId().'/list?folder=INBOX')['total']);
        self::assertSame(1, $this->api('GET', '/api/mail/'.$a->getId().'/list?folder=Archive')['total']);
    }

    public function testSharedMailboxLockAndAccess(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $clara = $this->member('clara');
        $info = $this->account(null, MailAccount::SHARED, 'info@firma.example');
        $em = $this->em();
        $em->persist(new SharedAccess($info, $anna));
        $em->persist(new SharedAccess($info, $ben));
        $em->flush();
        $this->put($info, 'Anfrage', 'Hallo');

        $this->client->loginUser($clara);
        $this->api('GET', '/api/mail/'.$info->getId().'/list');
        self::assertSame(404, $this->httpStatus());

        $this->client->loginUser($ben);
        $r = $this->api('GET', '/api/mail/'.$info->getId().'/list');
        $thread = $r['threads'][0]['thread'];
        self::assertSame('open', $r['threads'][0]['state']['status']);
        $this->api('POST', '/api/mail/'.$info->getId().'/lock', ['thread' => $thread]);
        self::assertSame(200, $this->httpStatus());

        $this->client->loginUser($anna);
        $this->api('POST', '/api/mail/'.$info->getId().'/lock', ['thread' => $thread]);
        self::assertSame(409, $this->httpStatus());
        $r = $this->api('GET', '/api/mail/'.$info->getId().'/list');
        self::assertSame('work', $r['threads'][0]['state']['status']);
        self::assertSame($ben->getId(), $r['threads'][0]['state']['live']);

        $this->client->loginUser($ben);
        $this->api('POST', '/api/mail/'.$info->getId().'/send', ['to' => ['kunde@example.de'], 'subject' => 'Re: Anfrage', 'html' => 'Gern', 'thread' => $thread]);
        $r = $this->api('GET', '/api/mail/'.$info->getId().'/list');
        self::assertSame('answered', $r['threads'][0]['state']['status']);
        self::assertSame($ben->getId(), $r['threads'][0]['state']['by']);
    }

    public function testAdminSetsUpAccounts(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $demo = ['imapHost' => 'demo', 'smtpHost' => 'demo', 'password' => 'x'];

        $this->client->loginUser($ben);
        $this->api('POST', '/api/admin/shared', ['address' => 'info@firma.example', 'members' => [$ben->getId()]] + $demo);
        self::assertSame(403, $this->httpStatus());

        $this->client->loginUser($anna);
        $shared = $this->api('POST', '/api/admin/shared', ['name' => 'Info', 'address' => 'info@firma.example', 'displayName' => 'Firma', 'members' => [$ben->getId()], 'login' => ''] + $demo);
        self::assertSame(200, $this->httpStatus());
        self::assertSame('demo', $shared['server']['imapHost']);
        self::assertSame('info@firma.example', $shared['server']['login']);
        // Servereinstellungen ändern
        $shared = $this->api('PATCH', '/api/admin/shared/'.$shared['id'], ['imapHost' => 'demo', 'imapPort' => 143, 'imapSecurity' => 'starttls', 'smtpHost' => 'demo', 'smtpPort' => 587, 'smtpSecurity' => 'starttls', 'login' => 'info']);
        self::assertSame([143, 'starttls', 587, 'info'], [$shared['server']['imapPort'], $shared['server']['imapSecurity'], $shared['server']['smtpPort'], $shared['server']['login']]);
        $box = $this->api('POST', '/api/admin/members/'.$ben->getId().'/accounts', ['name' => 'Büro', 'address' => 'ben@firma.example'] + $demo);
        self::assertSame(200, $this->httpStatus());
        self::assertSame('demo', $box['server']['imapHost']);
        self::assertSame(['ben@firma.example'], array_column($this->api('GET', '/api/admin/accounts'), 'address'));
        $box = $this->api('PATCH', '/api/admin/members/'.$ben->getId().'/accounts/'.$box['id'], ['name' => 'Kanzlei']);
        self::assertSame('Kanzlei', $box['name']);
        // Die eigenen Postfächer des Admins tauchen bei Ben nicht auf
        self::assertSame([], $this->api('GET', '/api/mail/accounts'));

        // Ben nutzt die Postfächer, sieht aber keine Zugangsdaten und kann nichts anlegen, ändern oder entfernen
        $this->client->loginUser($ben);
        $acc = $this->api('GET', '/api/mail/accounts');
        self::assertSame(['Kanzlei', 'Info'], array_column($acc, 'name'));
        self::assertArrayNotHasKey('server', $acc[0]);
        $this->api('POST', '/api/mail/accounts', ['address' => 'ben@privat.example'] + $demo);
        self::assertContains($this->httpStatus(), [404, 405]);
        $this->api('PATCH', '/api/mail/accounts/'.$acc[0]['id'], ['name' => 'Anders']);
        self::assertContains($this->httpStatus(), [404, 405]);
        $this->api('DELETE', '/api/mail/accounts/'.$acc[0]['id']);
        self::assertContains($this->httpStatus(), [404, 405]);
        $this->api('DELETE', '/api/admin/members/'.$ben->getId().'/accounts/'.$acc[0]['id']);
        self::assertSame(403, $this->httpStatus());
        self::assertCount(2, $this->api('GET', '/api/mail/accounts'));

        // Nur der Admin entfernt
        $this->client->loginUser($anna);
        $this->api('DELETE', '/api/admin/members/'.$ben->getId().'/accounts/'.$acc[0]['id']);
        self::assertSame(200, $this->httpStatus());
        $this->client->loginUser($ben);
        self::assertSame(['Info'], array_column($this->api('GET', '/api/mail/accounts'), 'name'));
    }

    public function testUndoAndSearch(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $info = $this->account(null, MailAccount::SHARED, 'info@firma.example');
        $this->em()->persist(new SharedAccess($info, $anna));
        $this->em()->flush();
        $this->put($info, 'Rechnung fehlt', 'Bitte Rechnung schicken');
        $this->client->loginUser($anna);
        $t = $this->api('GET', '/api/mail/'.$info->getId().'/list')['threads'][0];

        // Erledigt ablegen und rückgängig machen: Mail und Stand kommen zurück
        $r = $this->api('POST', '/api/mail/'.$info->getId().'/action', ['folder' => 'INBOX', 'uids' => $t['uids'], 'action' => 'archive', 'thread' => $t['thread']]);
        self::assertSame('Archive', $r['moved']['folder']);
        self::assertSame('open', $r['prev']['status']);
        $this->api('POST', '/api/mail/'.$info->getId().'/action', ['folder' => 'Archive', 'uids' => $r['moved']['uids'], 'action' => 'move', 'target' => 'INBOX', 'thread' => $t['thread'], 'restore' => $r['prev']]);
        $back = $this->api('GET', '/api/mail/'.$info->getId().'/list')['threads'];
        self::assertCount(1, $back);
        self::assertSame('open', $back[0]['state']['status']);

        // Suche im Konto und in Terminen
        self::assertSame('Rechnung fehlt', $this->api('GET', '/api/mail/'.$info->getId().'/search?q=rechnung')[0]['subject']);
        $this->api('POST', '/api/events', ['kind' => 'event', 'title' => 'Rechnungslauf', 'start' => '2027-01-04T10:00', 'end' => '2027-01-04T11:00']);
        self::assertSame('Rechnungslauf', $this->api('GET', '/api/search/events?q=rechnung')[0]['title']);
    }

    public function testInternalMailServersAreRejected(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->member('ben');
        $this->client->loginUser($anna);
        foreach ([['127.0.0.1', 'smtp.example.org'], ['demo', '10.0.0.5'], ['192.168.178.1', '192.168.178.1']] as [$imap, $smtp]) {
            $r = $this->api('POST', '/api/admin/members/'.$anna->getId().'/accounts', ['address' => 'anna@firma.example', 'password' => 'x', 'imapHost' => $imap, 'smtpHost' => $smtp]);
            self::assertSame(422, $this->httpStatus(), $imap.' / '.$smtp);
            self::assertStringContainsString('internen Netz', $r['error']);
        }
        $this->api('POST', '/api/admin/shared', ['address' => 'info@firma.example', 'password' => 'x', 'imapHost' => '172.16.0.9', 'smtpHost' => '172.16.0.9', 'members' => []]);
        self::assertSame(422, $this->httpStatus());
        self::assertSame([], $this->api('GET', '/api/mail/accounts'));
    }
}
