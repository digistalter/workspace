<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\MailAccount;
use App\Entity\Member;
use App\Entity\SharedAccess;
use App\Mail\DemoGateway;

final class MailRuleTest extends WorkspaceTestCase
{
    private function account(?Member $owner, string $kind = MailAccount::PROTECTED, string $addr = 'anna@firma.example'): MailAccount
    {
        $a = new MailAccount($owner, $kind, 'Büro', $addr, 'Anna');
        $a->setServer('demo', 993, 'ssl', 'demo', 465, 'ssl', $addr);
        $this->em()->persist($a);
        $this->em()->flush();
        static::getContainer()->get(DemoGateway::class)->reset($a);

        return $a;
    }

    private function put(MailAccount $a, string $subject, string $from): void
    {
        static::getContainer()->get(DemoGateway::class)->put($a, 'INBOX', ['from' => 'Absender', 'fromAddr' => $from, 'to' => [], 'cc' => [], 'subject' => $subject, 'date' => date(DATE_ATOM),
            'seen' => false, 'messageId' => bin2hex(random_bytes(4)).'@example.de', 'inReplyTo' => '', 'references' => [], 'html' => '<p>Text</p>', 'text' => 'Text', 'attachments' => []]);
    }

    /** @return list<string> Betreffs im Ordner */
    private function subjects(MailAccount $a, string $folder): array
    {
        $out = [];
        foreach ($this->api('GET', '/api/mail/'.$a->getId().'/list?folder='.rawurlencode($folder))['threads'] as $t) {
            $out[] = $t['subject'];
        }
        sort($out);

        return $out;
    }

    public function testRuleSortsNewMailsAndOnRequestExistingOnes(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $a = $this->account($anna);
        $id = $a->getId();
        $this->put($a, 'Alte Bestellung', 'shop@amazon.de');
        $this->client->loginUser($anna);
        $this->api('POST', "/api/mail/$id/folders", ['action' => 'create', 'path' => 'Bestellungen']);

        $cond = [['f' => 'from', 'op' => 'ends', 'v' => ' @Amazon.de ']];
        self::assertSame(['count' => 1, 'latest' => 'Alte Bestellung'], $this->api('POST', "/api/mail/$id/rules/preview", ['conditions' => $cond]));
        $this->api('POST', "/api/mail/$id/rules", ['conditions' => [['f' => 'from', 'op' => 'ends', 'v' => '']], 'target' => 'Bestellungen']);
        self::assertSame(422, $this->httpStatus());
        $r = $this->api('POST', "/api/mail/$id/rules", ['conditions' => $cond, 'target' => 'Bestellungen', 'markRead' => true]);
        self::assertSame([[['f' => 'from', 'op' => 'ends', 'v' => '@amazon.de']], 0], [$r['rule']['conditions'], $r['moved']]);

        // Neue Mails: nur die passende wandert, als gelesen; die alte bleibt
        $this->put($a, 'Versandbestätigung', 'versand@amazon.de');
        $this->put($a, 'Angebot', 'kunde@example.de');
        self::assertSame(['Alte Bestellung', 'Angebot'], $this->subjects($a, 'INBOX'));
        $moved = $this->api('GET', "/api/mail/$id/list?folder=Bestellungen")['threads'];
        self::assertSame([['Versandbestätigung', true]], array_map(static fn ($t) => [$t['subject'], $t['seen']], $moved));

        // Auf Wunsch auch die vorhandenen
        $r = $this->api('PATCH', "/api/mail/$id/rules/".$r['rule']['id'], ['conditions' => $cond, 'target' => 'Bestellungen', 'markRead' => true, 'applyExisting' => true]);
        self::assertSame([1, 2], [$r['moved'], $r['rule']['hits']]);
        self::assertSame(['Angebot'], $this->subjects($a, 'INBOX'));

        // Pausiert: nichts passiert
        $this->api('PATCH', "/api/mail/$id/rules/".$r['rule']['id'], ['enabled' => false]);
        $this->put($a, 'Noch eine', 'versand@amazon.de');
        self::assertSame(['Angebot', 'Noch eine'], $this->subjects($a, 'INBOX'));
    }

    public function testFirstMatchingRuleWinsAndFoldersCarryRules(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $a = $this->account($anna);
        $id = $a->getId();
        $this->client->loginUser($anna);
        foreach (['Rechnungen', 'Telekom'] as $f) {
            $this->api('POST', "/api/mail/$id/folders", ['action' => 'create', 'path' => $f]);
        }
        $tel = $this->api('POST', "/api/mail/$id/rules", ['conditions' => [['f' => 'from', 'op' => 'ends', 'v' => 'telekom.de']], 'target' => 'Telekom'])['rule'];
        $inv = $this->api('POST', "/api/mail/$id/rules", ['conditions' => [['f' => 'subject', 'op' => 'contains', 'v' => 'rechnung']], 'target' => 'Rechnungen'])['rule'];
        // Rechnung zuerst
        $this->api('POST', "/api/mail/$id/rules/order", ['ids' => [$inv['id'], $tel['id']]]);
        $this->put($a, 'Ihre Rechnung', 'info@telekom.de');
        $this->put($a, 'Tarifwechsel', 'info@telekom.de');
        self::assertSame([], $this->subjects($a, 'INBOX'));
        self::assertSame(['Ihre Rechnung'], $this->subjects($a, 'Rechnungen'));

        // Umbenennen nimmt die Regel mit, Löschen entfernt sie
        $this->api('POST', "/api/mail/$id/folders", ['action' => 'rename', 'path' => 'Telekom', 'newPath' => 'Telefon']);
        $all = $this->api('GET', '/api/mail/rules')[0]['rules'];
        self::assertSame(['Rechnungen', 'Telefon'], array_column($all, 'target'));
        $this->api('POST', "/api/mail/$id/folders", ['action' => 'delete', 'path' => 'Telefon']);
        self::assertSame(['Rechnungen'], array_column($this->api('GET', '/api/mail/rules')[0]['rules'], 'target'));
    }

    public function testSharedMailboxRulesAndFoldersOnlyForAdmin(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $info = $this->account(null, MailAccount::SHARED, 'info@firma.example');
        $own = $this->account($ben, MailAccount::PROTECTED, 'ben@firma.example');
        $this->em()->persist(new SharedAccess($info, $anna));
        $this->em()->persist(new SharedAccess($info, $ben));
        $this->em()->flush();
        $id = $info->getId();

        $this->client->loginUser($ben);
        $manage = array_column($this->api('GET', '/api/mail/accounts'), 'manage', 'address');
        self::assertSame(['ben@firma.example' => true, 'info@firma.example' => false], $manage);
        $this->api('POST', "/api/mail/$id/folders", ['action' => 'create', 'path' => 'Anfragen']);
        self::assertSame(403, $this->httpStatus());
        $this->api('POST', "/api/mail/$id/rules", ['conditions' => [['f' => 'subject', 'op' => 'contains', 'v' => 'x']], 'target' => 'Archive']);
        self::assertSame(403, $this->httpStatus());
        // Ben sieht nur sein eigenes Postfach in den Regeln
        self::assertSame(['ben@firma.example'], array_column($this->api('GET', '/api/mail/rules'), 'address'));

        $this->client->loginUser($anna);
        $this->api('POST', "/api/mail/$id/folders", ['action' => 'create', 'path' => 'Anfragen']);
        self::assertSame(200, $this->httpStatus());
        $this->api('POST', "/api/mail/$id/rules", ['conditions' => [['f' => 'subject', 'op' => 'contains', 'v' => 'anfrage']], 'target' => 'Anfragen']);
        self::assertSame(200, $this->httpStatus());
        self::assertSame(['info@firma.example'], array_column($this->api('GET', '/api/mail/rules'), 'address'));
        // Bens eigenes Postfach bleibt für Anna unsichtbar
        $this->api('POST', '/api/mail/'.$own->getId().'/rules/preview', ['conditions' => []]);
        self::assertSame(404, $this->httpStatus());
    }
}
