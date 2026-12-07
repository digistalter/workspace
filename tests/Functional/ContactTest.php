<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Member;

final class ContactTest extends WorkspaceTestCase
{
    public function testPrivateSharedAndMerge(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->client->loginUser($anna);
        $c = $this->api('POST', '/api/contacts', ['name' => 'Thomas Möller', 'address' => 'T.Moeller@example.de', 'phone' => '0211 1']);
        self::assertSame('t.moeller@example.de', $c['address']);
        self::assertFalse($c['shared']);
        $this->api('POST', '/api/contacts', ['name' => 'X', 'address' => 'x@example.de', 'birthday' => '31.02.']);
        self::assertSame(422, $this->httpStatus());

        // Ben sieht den privaten Kontakt nicht und legt denselben gemeinsam an
        $this->client->loginUser($ben);
        self::assertSame([], $this->api('GET', '/api/contacts'));
        $s = $this->api('POST', '/api/contacts', ['name' => 'Thomas Möller', 'address' => 't.moeller@example.de', 'phone' => '0211 2', 'note' => 'Kunde', 'shared' => true]);
        self::assertTrue($s['shared']);

        // Bei Anna: einmal in der Liste, als gemeinsamer, „Doppelt“ wegen abweichendem Telefon; die Notiz fehlte privat und stört nicht
        $this->client->loginUser($anna);
        $list = $this->api('GET', '/api/contacts');
        self::assertCount(1, $list);
        self::assertTrue($list[0]['shared']);
        self::assertSame(['phone'], $list[0]['dup']['fields']);
        $this->api('POST', '/api/contacts/'.$s['id'].'/merge', ['pick' => ['phone' => 'mine']]);
        $list = $this->api('GET', '/api/contacts');
        self::assertNull($list[0]['dup']);
        self::assertSame('0211 1', $list[0]['phone']);
        self::assertSame('anna', $this->em()->find(Member::class, $list[0]['by'])?->getLogin());

        // Nur noch für Anna: Ben sieht ihn nicht mehr
        $this->api('PATCH', '/api/contacts/'.$s['id'], ['shared' => false]);
        $this->client->loginUser($ben);
        self::assertSame([], $this->api('GET', '/api/contacts'));
    }

    public function testDeleteRestoreAndSuggest(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->client->loginUser($anna);
        $c = $this->api('POST', '/api/contacts', ['name' => 'Lisa Hoffmann', 'address' => 'lisa@cafe.example']);
        self::assertSame('lisa@cafe.example', $this->api('GET', '/api/contacts/suggest?q=hoff')[0]['addr']);
        $this->api('DELETE', '/api/contacts/'.$c['id']);
        self::assertSame([], $this->api('GET', '/api/contacts'));
        $this->api('POST', '/api/contacts/'.$c['id'].'/restore');
        self::assertCount(1, $this->api('GET', '/api/contacts'));
    }

    public function testBirthdaysInCalendar(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->client->loginUser($anna);
        $this->api('POST', '/api/contacts', ['name' => 'Schaltjahr', 'address' => 'leap@example.de', 'birthday' => '29.02.2000']);
        $sh = $this->api('POST', '/api/contacts', ['name' => 'Kunde', 'address' => 'kunde@example.de', 'birthday' => '10.03.', 'shared' => true]);
        $r = $this->api('GET', '/api/calendar?from=2027-02-01&to=2027-03-31');
        self::assertSame('Schaltjahr', $r['birthdays']['2027-02-28'][0]['name']);
        self::assertSame(27, $r['birthdays']['2027-02-28'][0]['age']);
        self::assertSame('Kunde', $r['birthdays']['2027-03-10'][0]['name']);
        // Gemeinsame Geburtstage nur, wenn man sie sehen will
        $this->client->loginUser($ben);
        $r = $this->api('GET', '/api/calendar?from=2027-02-01&to=2027-03-31');
        self::assertArrayNotHasKey('2027-03-10', $r['birthdays']);
        $this->api('PATCH', '/api/contacts/'.$sh['id'], ['bdayShow' => true]);
        $r = $this->api('GET', '/api/calendar?from=2027-02-01&to=2027-03-31');
        self::assertArrayHasKey('2027-03-10', $r['birthdays']);
    }

    public function testDetailsShowRecentMailsFromOwnMailboxesOnly(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $mk = function (Member $m, string $addr): \App\Entity\MailAccount {
            $a = new \App\Entity\MailAccount($m, \App\Entity\MailAccount::PROTECTED, 'Büro', $addr, $m->getName());
            $a->setServer('demo', 993, 'ssl', 'demo', 465, 'ssl', $addr);
            $this->em()->persist($a);
            $this->em()->flush();
            static::getContainer()->get(\App\Mail\DemoGateway::class)->reset($a);

            return $a;
        };
        $demo = static::getContainer()->get(\App\Mail\DemoGateway::class);
        $put = static fn ($a, string $from, string $subj) => $demo->put($a, 'INBOX', ['from' => 'Lisa', 'fromAddr' => $from, 'to' => [], 'cc' => [], 'subject' => $subj, 'date' => date(DATE_ATOM), 'seen' => false, 'messageId' => bin2hex(random_bytes(4)).'@x', 'inReplyTo' => '', 'references' => [], 'html' => 'Hallo', 'text' => 'Hallo', 'attachments' => []]);
        $put($mk($anna, 'anna@firma.example'), 'lisa@cafe.example', 'Angebot Logo');
        $put($mk($ben, 'ben@firma.example'), 'lisa@cafe.example', 'Nur bei Ben');
        $this->client->loginUser($anna);
        $c = $this->api('POST', '/api/contacts', ['name' => 'Lisa', 'address' => 'lisa@cafe.example', 'shared' => true]);
        $d = $this->api('GET', '/api/contacts/'.$c['id'].'/details');
        self::assertSame(['Angebot Logo'], array_column($d['mails'], 'subject'));
    }

    public function testCompanyAndNames(): void
    {
        $this->client->loginUser($this->member('anna', \App\Entity\Member::ROLE_ADMIN));
        $person = $this->api('POST', '/api/contacts', ['firstName' => 'Lena', 'lastName' => 'Berg', 'company' => '', 'address' => 'lena@example.de']);
        self::assertSame('Lena Berg', $person['name']);
        $firm = $this->api('POST', '/api/contacts', ['firstName' => '', 'lastName' => '', 'company' => 'Druckerei Hahn GmbH', 'address' => 'info@hahn.example']);
        self::assertSame('Druckerei Hahn GmbH', $firm['name']);
        $both = $this->api('POST', '/api/contacts', ['firstName' => 'Tom', 'lastName' => 'Hahn', 'company' => 'Druckerei Hahn GmbH', 'address' => 'tom@hahn.example']);
        self::assertSame('Tom Hahn', $both['name']);
        self::assertSame('Druckerei Hahn GmbH', $both['company']);
        // Firma nachträglich leeren: Name bleibt die Person
        self::assertSame('Tom Hahn', $this->api('PATCH', '/api/contacts/'.$both['id'], ['company' => ''])['name']);
        // Suche beim Schreiben findet auch die Firma
        self::assertContains('lena@example.de', array_column($this->api('GET', '/api/contacts/suggest?q=berg&account=0'), 'addr'));
        self::assertContains('info@hahn.example', array_column($this->api('GET', '/api/contacts/suggest?q=druckerei&account=0'), 'addr'));

        // Ältere Kontakte mit nur einem Namen werden sinnvoll aufgeteilt
        $old = $this->api('POST', '/api/contacts', ['name' => 'Anna Maria Kern', 'address' => 'am@example.de']);
        self::assertSame(['Anna Maria', 'Kern', ''], [$old['firstName'], $old['lastName'], $old['company']]);
        $oldFirm = $this->api('POST', '/api/contacts', ['name' => 'Kern Design GmbH & Co. KG', 'address' => 'kd@example.de']);
        self::assertSame(['', '', 'Kern Design GmbH & Co. KG'], [$oldFirm['firstName'], $oldFirm['lastName'], $oldFirm['company']]);
        // Ändert man nur die Firma, bleibt der aufgeteilte Name erhalten
        $p = $this->api('PATCH', '/api/contacts/'.$old['id'], ['company' => 'Kern Design']);
        self::assertSame(['Anna Maria Kern', 'Anna Maria', 'Kern', 'Kern Design'], [$p['name'], $p['firstName'], $p['lastName'], $p['company']]);
    }
}
