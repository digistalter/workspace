<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\Theme;
use PHPUnit\Framework\TestCase;

final class ThemeTest extends TestCase
{
    /** Jede denkbare Farbe ergibt lesbare Buttons, Markierungen und Text, hell wie dunkel */
    public function testEveryColorStaysReadable(): void
    {
        $colors = [...Theme::PRESETS, '#ffffff', '#000000', '#ffff00', '#f5d90a', '#00ff00', '#7fffd4', '#ff00ff', '#808080', '#0000ff', '#1c1c1a', '#fdeee7'];
        for ($i = 0; $i < 200; ++$i) {
            $colors[] = sprintf('#%06x', random_int(0, 0xFFFFFF));
        }
        foreach ($colors as $c) {
            $v = Theme::vars($c);
            foreach (['light' => '#ffffff', 'dark' => '#1c1c1a'] as $mode => $bg) {
                $x = $v[$mode];
                self::assertGreaterThanOrEqual(3.0, Theme::contrast($x['--accent'], $bg), "$c $mode Markierung");
                self::assertGreaterThanOrEqual(4.5, Theme::contrast($x['--accent-ink'], $bg), "$c $mode Text");
                self::assertGreaterThanOrEqual(4.5, Theme::contrast($x['--rail-on'], $x['--rail-on-bg']), "$c $mode aktiver Menüpunkt");
                self::assertGreaterThanOrEqual(3.0, Theme::contrast($x['--on-accent'], $x['--accent']), "$c $mode Schrift auf Buttons");
            }
            self::assertGreaterThanOrEqual(4.5, Theme::contrast($v['light']['--toast-link'], '#262624'), "$c Hinweis-Link");
        }
    }

    public function testDefaultNeedsNoExtraStyles(): void
    {
        self::assertSame('', Theme::css(Theme::DEFAULT));
        self::assertSame('', Theme::css('rot; } body { display:none'));
        self::assertStringStartsWith(':root{--accent:', Theme::css('#2f6fdb'));
    }
}
