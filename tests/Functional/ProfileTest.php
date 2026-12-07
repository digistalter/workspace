<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\MailAccount;
use App\Entity\Member;

final class ProfileTest extends WorkspaceTestCase
{
    private function jpeg(): string
    {
        return 'data:image/jpeg;base64,'.base64_encode((string) file_get_contents(__DIR__.'/../fixtures/avatar.jpg'));
    }

    public function testOwnPictureCanBeUploadedSeenByOthersAndRemoved(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->client->loginUser($ben);

        $r = $this->api('POST', '/api/account/avatar', ['image' => $this->jpeg()]);
        self::assertSame(200, $this->httpStatus());
        self::assertMatchesRegularExpression('/^[a-f0-9]{8}$/', $r['avatar']);

        $this->client->loginUser($anna);
        $this->client->request('GET', '/api/avatar/'.$ben->getId());
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/jpeg');
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        $members = $this->api('GET', '/api/admin/workspace')['members'];
        self::assertSame($r['avatar'], array_values(array_filter($members, static fn ($m) => 'ben' === $m['login']))[0]['avatar']);

        $this->client->loginUser($ben);
        $this->api('DELETE', '/api/account/avatar');
        $this->client->request('GET', '/api/avatar/'.$ben->getId());
        self::assertResponseStatusCodeSame(404);
    }

    public function testAdminSetsPictureForSharedMailbox(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->client->loginUser($anna);
        $box = $this->api('POST', '/api/admin/shared', ['name' => 'Info', 'address' => 'info@firma.example', 'displayName' => 'Firma', 'members' => [$ben->getId()], 'imapHost' => 'demo', 'smtpHost' => 'demo', 'password' => 'x']);
        self::assertNull($box['avatar']);

        $this->client->loginUser($ben);
        $this->api('POST', '/api/admin/shared/'.$box['id'].'/avatar', ['image' => $this->jpeg()]);
        self::assertSame(403, $this->httpStatus());

        $this->client->loginUser($anna);
        $v = $this->api('POST', '/api/admin/shared/'.$box['id'].'/avatar', ['image' => $this->jpeg()])['avatar'];
        self::assertMatchesRegularExpression('/^[a-f0-9]{8}$/', $v);

        $this->client->loginUser($ben);
        $acc = array_values(array_filter($this->api('GET', '/api/mail/accounts'), static fn ($a) => $a['shared']))[0];
        self::assertSame($v, $acc['avatar']);
        $this->client->request('GET', '/api/box-avatar/'.$box['id']);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/jpeg');

        $this->client->loginUser($anna);
        $this->api('DELETE', '/api/admin/shared/'.$box['id'].'/avatar');
        $this->client->request('GET', '/api/box-avatar/'.$box['id']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testOnlySmallJpegsAreAccepted(): void
    {
        $this->client->loginUser($this->member('ben'));
        $png = 'data:image/png;base64,'.base64_encode("\x89PNG\r\n\x1a\nxxxx");
        foreach ([$png, 'data:image/jpeg;base64,'.base64_encode('<?php echo 1;'), 'data:image/jpeg;base64,'.base64_encode("\xFF\xD8".str_repeat('a', 500 * 1024))] as $img) {
            $r = $this->api('POST', '/api/account/avatar', ['image' => $img]);
            self::assertSame(422, $this->httpStatus());
            self::assertArrayHasKey('error', $r);
        }
    }

    public function testAvatarsNeedLogin(): void
    {
        $this->client->request('GET', '/api/avatar/1');
        self::assertResponseRedirects('/anmelden');
    }

    public function testOnlyTheAdminSetsSignatures(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        foreach ([[$ben, 'ben@firma.example'], [null, 'info@firma.example']] as [$owner, $addr]) {
            $acc = new MailAccount($owner, $owner ? MailAccount::PROTECTED : MailAccount::SHARED, 'Büro', $addr, 'Ben');
            $acc->setServer('demo', 993, 'ssl', 'demo', 465, 'ssl', $addr);
            $this->em()->persist($acc);
            if (null === $owner) {
                $this->em()->persist(new \App\Entity\SharedAccess($acc, $ben));
            }
        }
        $this->em()->flush();

        $this->client->loginUser($ben);
        $this->api('PATCH', '/api/admin/members/'.$ben->getId(), ['signature' => 'Selbst gemacht']);
        self::assertSame(403, $this->httpStatus());

        $this->client->loginUser($anna);
        self::assertSame("Ben Roth\nFirma GmbH", $this->api('PATCH', '/api/admin/members/'.$ben->getId(), ['signature' => "Ben Roth\nFirma GmbH"])['signature']);

        // Gilt für alle Postfächer von Ben, auch das gemeinsame
        $this->client->loginUser($ben);
        self::assertSame(["Ben Roth\nFirma GmbH", "Ben Roth\nFirma GmbH"], array_column($this->api('GET', '/api/mail/accounts'), 'signature'));

        // Mails und Kontakte erkennen Kolleginnen an der Adresse ihres persönlichen Postfachs, nicht am gemeinsamen
        $people = array_column($this->api('GET', '/api/people'), 'addresses', 'name');
        self::assertSame(['ben@firma.example'], $people[$ben->getName()]);
    }
}
