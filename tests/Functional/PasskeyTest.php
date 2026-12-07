<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Member;
use App\Tests\Support\SoftAuthenticator;

final class PasskeyTest extends WorkspaceTestCase
{
    public function testRegisterAndSignInWithPasskey(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $key = new SoftAuthenticator();

        // Anlegen unter „Mein Zugang“
        $this->client->loginUser($anna);
        $o = $this->api('POST', '/api/account/passkeys/options');
        self::assertSame('localhost', $o['rp']['id']);
        $r = $this->api('POST', '/api/account/passkeys', ['name' => 'Laptop', 'response' => $key->create($o)]);
        self::assertSame(200, $this->httpStatus(), json_encode($r) ?: '');
        self::assertSame('Laptop', $this->api('GET', '/api/account/passkeys')[0]['name']);
        // Einziger zweiter Faktor wäre weg? App-Code ist noch da, also erlaubt; aber nicht ohne App-Code
        $this->client->request('GET', '/abmelden');

        // Anmelden: Passwort, dann Passkey (wird vorgeschlagen)
        $crawler = $this->client->request('GET', '/anmelden');
        $this->client->submit($crawler->selectButton('Weiter')->form(['login' => 'anna', 'password' => 'test-passwort-123']));
        $crawler = $this->client->request('GET', '/anmelden/bestaetigen');
        self::assertSelectorExists('[data-passkey-login]');
        $this->client->request('GET', '/anmelden/passkey');
        $req = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertNotEmpty($req['allowCredentials']);

        // Falsche Antwort (fremder Schlüssel) scheitert
        $form = $crawler->filter('form[data-passkey-form]')->form();
        $other = new SoftAuthenticator();
        $form->setValues(['code' => (string) json_encode($other->get($req, 'ws-'.$anna->getId()))]);
        $this->client->submit($form);
        $this->client->request('GET', '/api/account', server: ['HTTP_X_WORKSPACE' => '1']);
        self::assertNotSame(200, $this->httpStatus());

        // Richtige Antwort meldet an
        $crawler = $this->client->request('GET', '/anmelden/bestaetigen');
        $this->client->request('GET', '/anmelden/passkey');
        $req = json_decode((string) $this->client->getResponse()->getContent(), true);
        $form = $crawler->filter('form[data-passkey-form]')->form();
        $form->setValues(['code' => (string) json_encode($key->get($req, 'ws-'.$anna->getId()))]);
        $this->client->submit($form);
        $data = $this->api('GET', '/api/account');
        self::assertSame(200, $this->httpStatus());
        self::assertSame('anna', $data['login']);
        self::assertNotNull($this->api('GET', '/api/account/passkeys')[0]['used']);
    }

    public function testLastFactorStays(): void
    {
        $ben = $this->member('ben', totp: null);
        $key = new SoftAuthenticator();
        $this->client->loginUser($ben);
        $this->api('POST', '/api/account/passkeys', ['name' => 'Handy', 'response' => $key->create($this->api('POST', '/api/account/passkeys/options'))]);
        $id = $this->api('GET', '/api/account/passkeys')[0]['id'];
        $this->api('DELETE', '/api/account/passkeys/'.$id);
        self::assertSame(422, $this->httpStatus());
    }
}
