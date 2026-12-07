<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Member;

final class WebAppTest extends WorkspaceTestCase
{
    public function testManifestAndIconsWorkWithoutLogin(): void
    {
        $this->client->request('GET', '/manifest.webmanifest');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/manifest+json');
        $m = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('standalone', $m['display']);
        self::assertSame('/', $m['start_url']);
        self::assertCount(4, $m['icons']);

        foreach ($m['icons'] as $icon) {
            $file = \dirname(__DIR__, 2).'/public'.parse_url($icon['src'], \PHP_URL_PATH);
            self::assertFileExists($file);
            $info = (array) getimagesize($file);
            self::assertSame([(int) $icon['sizes'], (int) $icon['sizes'], 'image/png'], [$info[0], $info[1], $info['mime']]);
        }
        $info = (array) getimagesize(\dirname(__DIR__, 2).'/public/app-icon/apple-180.png');
        self::assertSame([180, 180], [$info[0], $info[1]]);
    }

    public function testPagesLinkTheManifest(): void
    {
        $this->client->request('GET', '/anmelden');
        self::assertSelectorExists('link[rel="manifest"][href="/manifest.webmanifest"]');
        self::assertSelectorExists('link[rel="apple-touch-icon"]');

        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        $this->client->request('GET', '/einstellungen/app');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('link[rel="manifest"]');
    }
}
