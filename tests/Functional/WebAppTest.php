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

        // Symbole entstehen aus der Farbe des Workspace
        foreach ([...array_column($m['icons'], 'src'), '/app-symbol/apple-180.png'] as $src) {
            $this->client->request('GET', $src);
            self::assertResponseIsSuccessful();
            $info = (array) getimagesizefromstring((string) file_get_contents($this->client->getResponse()->getFile()->getPathname()));
            $size = (int) preg_replace('/\D/', '', (string) preg_replace('/\.png.*$/', '', (string) strrchr((string) parse_url($src, \PHP_URL_PATH), '-')));
            self::assertSame([$size, $size, 'image/png'], [$info[0], $info[1], $info['mime']]);
        }
        $this->client->request('GET', '/app-symbol/any-77.png');
        self::assertResponseStatusCodeSame(404);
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
