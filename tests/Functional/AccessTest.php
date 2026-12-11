<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Member;
use OTPHP\TOTP;

final class AccessTest extends WorkspaceTestCase
{
    public function testEveryResponseIsHiddenFromSearchEngines(): void
    {
        $this->client->request('GET', '/anmelden');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex, nofollow, noarchive, nosnippet');
        self::assertStringContainsString("frame-ancestors 'none'", (string) $this->client->getResponse()->headers->get('Content-Security-Policy'));
    }

    public function testPagesNeedLogin(): void
    {
        $this->client->request('GET', '/einstellungen/zugang');
        self::assertResponseRedirects('/anmelden');
        $this->client->request('GET', '/api/account');
        self::assertResponseRedirects('/anmelden');
    }

    public function testInstallIsLockedAfterInstallation(): void
    {
        $this->client->request('GET', '/install');
        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextContains('h2', 'Bereits eingerichtet');
    }

    public function testLoginNeedsPasswordAndSecondFactor(): void
    {
        $this->member('anna', Member::ROLE_ADMIN);
        $crawler = $this->client->request('GET', '/anmelden');
        $this->client->submit($crawler->selectButton('Weiter')->form(['login' => 'anna', 'password' => 'falsch-falsch-1']));
        $this->client->followRedirect();
        self::assertSelectorTextContains('.err', 'Benutzername oder Passwort stimmt nicht.');

        $crawler = $this->client->request('GET', '/anmelden');
        $this->client->submit($crawler->selectButton('Weiter')->form(['login' => 'anna', 'password' => 'test-passwort-123']));
        $this->client->followRedirects();
        $crawler = $this->client->request('GET', '/');
        self::assertSelectorTextContains('h2', 'Bestätigen');

        $this->client->submit($crawler->selectButton('Bestätigen')->form(['code' => '000000']));
        self::assertSelectorTextContains('.err', 'Der Code stimmt nicht.');

        $code = TOTP::createFromSecret('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP')->now();
        $crawler = $this->client->request('GET', '/anmelden/bestaetigen');
        $this->client->submit($crawler->selectButton('Bestätigen')->form(['code' => $code]));
        self::assertSelectorExists('#app');
        $data = $this->api('GET', '/api/account');
        self::assertSame('anna', $data['login']);
        self::assertSame('login', $this->em()->getRepository(\App\Entity\AuditEntry::class)->findOneBy([], ['id' => 'DESC'])?->getEvent());
        self::assertCount(1, $data['sessions']);
    }

    public function testAtMostFiveDevices(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $em = $this->em();
        // Fünf andere Geräte, dazu ein abgelaufenes, das nicht mehr zählt
        foreach (range(1, 6) as $i) {
            $s = new \App\Entity\MemberSession(str_repeat((string) $i, 26), $anna, 'Mozilla/5.0 (Gerät '.$i.')', false);
            if (6 === $i) {
                (new \ReflectionProperty(\App\Entity\MemberSession::class, 'lastSeen'))->setValue($s, new \DateTimeImmutable('-9 hours'));
            }
            $em->persist($s);
        }
        $em->flush();

        $this->client->loginUser($anna);
        $this->client->request('GET', '/kalender');
        self::assertResponseRedirects('/anmelden/geraete');
        $this->api('GET', '/api/account');
        self::assertSame(409, $this->httpStatus());
        $page = $this->client->request('GET', '/anmelden/geraete');
        self::assertSelectorTextContains('h2', 'Zu viele Geräte');
        self::assertCount(5, $page->filter('.devrow'));

        $this->client->submit($page->filter('.devrow button')->first()->form());
        self::assertResponseRedirects('/');
        $data = $this->api('GET', '/api/account');
        self::assertSame(200, $this->httpStatus());
        self::assertCount(5, $data['sessions']);
        self::assertSame(1, \count(array_filter($data['sessions'], static fn ($x) => $x['current'])));
    }

    public function testApiRejectsChangesWithoutOwnHeader(): void
    {
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        $this->api('POST', '/api/admin/invitations', ['name' => 'Ben'], header: false);
        self::assertSame(403, $this->httpStatus());
    }

    public function testUsersCannotUseAdministration(): void
    {
        $this->client->loginUser($this->member('ben'));
        $this->api('GET', '/api/admin/workspace');
        self::assertSame(403, $this->httpStatus());
    }

    public function testCronNeedsSecret(): void
    {
        $this->client->request('GET', '/cron/'.str_repeat('0', 32));
        self::assertResponseStatusCodeSame(404);
        $secret = static::getContainer()->get(\App\Install\InstallState::class)->cronSecret();
        $this->client->request('GET', '/cron/'.$secret);
        self::assertResponseIsSuccessful();
        self::assertTrue(json_decode((string) $this->client->getResponse()->getContent(), true)['ran']);
    }

    public function testSecondFactorIsLockedAfterFiveWrongCodes(): void
    {
        $this->member('anna', Member::ROLE_ADMIN);
        static::getContainer()->get('limiter.two_factor')->create('anna')->reset();
        $login = function (): void {
            $crawler = $this->client->request('GET', '/anmelden');
            $this->client->submit($crawler->selectButton('Weiter')->form(['login' => 'anna', 'password' => 'test-passwort-123']));
        };
        $login();
        for ($i = 0; $i < 5; ++$i) {
            $crawler = $this->client->request('GET', '/anmelden/bestaetigen');
            $this->client->submit($crawler->selectButton('Bestätigen')->form(['code' => '000000']));
        }
        self::assertResponseRedirects('/anmelden?gesperrt=1');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.err', 'Zu viele falsche Codes');

        // Danach ist auch die Anmeldung mit Passwort 15 Minuten gebremst
        $login();
        $this->client->followRedirect();
        self::assertSelectorTextContains('.err', 'Zu viele Fehlversuche');
        static::getContainer()->get('limiter.two_factor')->create('anna')->reset();
    }

    public function testCorrectCodeDoesNotHelpWhileLocked(): void
    {
        $this->member('anna', Member::ROLE_ADMIN);
        $crawler = $this->client->request('GET', '/anmelden');
        $this->client->submit($crawler->selectButton('Weiter')->form(['login' => 'anna', 'password' => 'test-passwort-123']));
        $limiter = static::getContainer()->get('limiter.two_factor')->create('anna');
        $limiter->consume(5);
        $crawler = $this->client->request('GET', '/anmelden/bestaetigen');
        $this->client->submit($crawler->selectButton('Bestätigen')->form(['code' => TOTP::createFromSecret('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP')->now()]));
        self::assertResponseRedirects('/anmelden?gesperrt=1');
        $this->client->request('GET', '/api/account', server: ['HTTP_X_WORKSPACE' => '1']);
        self::assertNotSame(200, $this->httpStatus());
    }
}
