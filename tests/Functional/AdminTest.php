<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Member;
use OTPHP\TOTP;

final class AdminTest extends WorkspaceTestCase
{
    public function testWorkspaceHasRoomForTenPeople(): void
    {
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        foreach (['Ben', 'Clara', 'Eva', 'David', 'Lena', 'Max', 'Tom', 'Ina', 'Jan'] as $name) {
            $r = $this->api('POST', '/api/admin/invitations', ['name' => $name]);
            self::assertSame(200, $this->httpStatus(), $name);
            self::assertStringContainsString('/einladung/', $r['link']);
        }
        $r = $this->api('POST', '/api/admin/invitations', ['name' => 'Mia']);
        self::assertSame(422, $this->httpStatus());
        self::assertSame('Der Workspace ist voll.', $r['error']);
    }

    public function testInvitationCreatesMemberWithSecondFactor(): void
    {
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        $link = $this->api('POST', '/api/admin/invitations', ['name' => 'Ben Roth', 'role' => 'user'])['link'];
        $path = parse_url($link, PHP_URL_PATH);
        $this->client->request('GET', '/abmelden');

        $crawler = $this->client->request('GET', $path);
        self::assertSelectorTextContains('h2', 'Willkommen, Ben');
        $this->client->submit($crawler->selectButton('Weiter')->form(['login' => 'ben', 'password' => 'ben-passwort-123', 'password2' => 'ben-passwort-123']));
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('h2', 'Zwei-Faktor einrichten');
        $secret = str_replace(' ', '', $crawler->filter('.manual b')->text());
        $this->client->submit($crawler->selectButton('Bestätigen')->form(['code' => TOTP::createFromSecret($secret)->now()]));
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('h2', 'Notfallcodes');
        self::assertCount(10, $crawler->filter('.codes span'));
        $this->client->submit($crawler->selectButton('Weiter')->form(['saved' => '1']));
        self::assertResponseRedirects('/anmelden');

        // Der Link ist danach verbraucht
        $this->client->request('GET', $path);
        self::assertResponseStatusCodeSame(410);
        $ben = $this->em()->getRepository(Member::class)->findOneBy(['login' => 'ben']);
        self::assertNotNull($ben);
        self::assertTrue($ben->hasTotp());
        self::assertSame(10, $ben->countBackupCodes());
    }

    public function testOnlyAdminCannotBeDemotedOrRemoved(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->client->loginUser($anna);
        $r = $this->api('PATCH', '/api/admin/members/'.$anna->getId(), ['role' => 'user']);
        self::assertSame(422, $this->httpStatus());
        self::assertStringContainsString('einzige Admin', $r['error']);
        $this->api('DELETE', '/api/admin/members/'.$anna->getId());
        self::assertSame(422, $this->httpStatus());
    }

    public function testHolidayStateAndRetention(): void
    {
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        $r = $this->api('PUT', '/api/admin/settings', ['holidayState' => 'Bayern', 'retentionYears' => 9]);
        self::assertSame('Bayern', $r['holidayState']);
        self::assertSame(5, $r['retentionYears']);
        $this->api('PUT', '/api/admin/settings', ['holidayState' => 'Mallorca']);
        self::assertSame(422, $this->httpStatus());
    }

    public function testWorkspaceAlwaysHasTheSameName(): void
    {
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        $r = $this->api('PUT', '/api/admin/settings', ['name' => 'Kern Design Studio']);
        self::assertSame('Workspace', $r['name']);
        $this->client->request('GET', '/kalender');
        self::assertSelectorTextContains('title', 'Workspace');
    }

    public function testMailboxesAndSignatureCanBePreparedForInvitedPeople(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->client->loginUser($anna);
        $demo = ['imapHost' => 'demo', 'smtpHost' => 'demo', 'password' => 'x'];
        $link = $this->api('POST', '/api/admin/invitations', ['name' => 'Ben Roth'])['link'];
        $inv = $this->api('GET', '/api/admin/workspace')['invitations'][0]['id'];

        // Vorbereiten: eigenes Postfach, Signatur, Zugriff auf ein gemeinsames Postfach
        $box = $this->api('POST', '/api/admin/invitations/'.$inv.'/accounts', ['name' => 'Büro', 'address' => 'ben@firma.example'] + $demo);
        self::assertSame($inv, $box['invitation']);
        $this->api('PATCH', '/api/admin/invitations/'.$inv, ['signature' => "Ben Roth\nFirma"]);
        $shared = $this->api('POST', '/api/admin/shared', ['name' => 'Info', 'address' => 'info@firma.example', 'members' => [$anna->getId()], 'invited' => [$inv]] + $demo);
        self::assertSame([$inv], $shared['invited']);
        self::assertSame("Ben Roth\nFirma", $this->api('GET', '/api/admin/workspace')['invitations'][0]['signature']);

        // Ben nimmt an: alles ist sofort da
        $this->client->request('GET', '/abmelden');
        $crawler = $this->client->request('GET', (string) parse_url($link, PHP_URL_PATH));
        $this->client->submit($crawler->selectButton('Weiter')->form(['login' => 'ben', 'password' => 'ben-passwort-123', 'password2' => 'ben-passwort-123']));
        $ben = $this->em()->getRepository(Member::class)->findOneBy(['login' => 'ben']);
        self::assertNotNull($ben);
        $this->em()->clear();
        $this->client->loginUser($this->em()->find(Member::class, $ben->getId()));
        $acc = $this->api('GET', '/api/mail/accounts');
        self::assertSame(['Büro', 'Info'], array_column($acc, 'name'));
        self::assertSame("Ben Roth\nFirma", $acc[0]['signature']);
    }

    public function testWithdrawnInvitationRemovesPreparedMailboxes(): void
    {
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        $this->api('POST', '/api/admin/invitations', ['name' => 'Ben Roth']);
        $inv = $this->api('GET', '/api/admin/workspace')['invitations'][0]['id'];
        $this->api('POST', '/api/admin/invitations/'.$inv.'/accounts', ['address' => 'ben@firma.example', 'imapHost' => 'demo', 'smtpHost' => 'demo', 'password' => 'x']);
        self::assertCount(1, $this->api('GET', '/api/admin/accounts'));
        $this->api('DELETE', '/api/admin/invitations/'.$inv);
        self::assertSame([], $this->api('GET', '/api/admin/accounts'));
    }
}
