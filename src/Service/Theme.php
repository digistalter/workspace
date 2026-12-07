<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Farbe des Workspace: Aus einer Farbe entstehen alle Abstufungen für hell und dunkel.
 * Reicht der Kontrast nicht, wird die Farbe abgedunkelt oder aufgehellt, bis Schrift und Buttons lesbar sind
 * (Buttons und Markierungen mindestens 3:1, Text in der Farbe mindestens 4,5:1).
 */
final class Theme
{
    public const DEFAULT = '#e95420';
    /** Vorschläge in der Einstellung, alle geprüft */
    public const PRESETS = ['#e95420', '#c7372f', '#b8336a', '#7a4fd6', '#2f6fdb', '#0f7f8c', '#2e8b57', '#5b6470'];

    private const LIGHT_BG = '#ffffff';
    private const DARK_BG = '#1c1c1a';
    private const TOAST_BG = '#262624';

    public static function valid(string $hex): bool
    {
        return 1 === preg_match('/^#[0-9a-f]{6}$/', $hex);
    }

    /** @return array{light: array<string, string>, dark: array<string, string>} */
    public static function vars(string $hex): array
    {
        $hex = strtolower($hex);
        $l = self::fit($hex, self::LIGHT_BG, 3.0, -1);
        $lSoft = self::mix($l, self::LIGHT_BG, 0.11);
        $lInk = self::fit($l, $lSoft, 4.5, -1);
        $d = self::fit($hex, self::DARK_BG, 3.0, 1);
        $dSoft = self::mix($d, self::DARK_BG, 0.2);
        $dInk = self::fit($d, $dSoft, 4.5, 1);
        $link = self::fit($hex, self::TOAST_BG, 4.5, 1);

        return [
            'light' => ['--accent' => $l, '--accent-hover' => self::shift($l, -0.06), '--accent-soft' => $lSoft, '--accent-ink' => $lInk, '--on-accent' => self::onColor($l),
                '--group' => $l, '--rail-on' => $lInk, '--rail-on-bg' => $lSoft, '--rail-mark' => $l, '--toast-link' => $link],
            'dark' => ['--accent' => $d, '--accent-hover' => self::shift($d, 0.06), '--accent-soft' => $dSoft, '--accent-ink' => $dInk, '--on-accent' => self::onColor($d),
                '--group' => $d, '--rail-on' => $dInk, '--rail-on-bg' => $dSoft, '--rail-mark' => $d, '--toast-link' => $link],
        ];
    }

    /** CSS für den Kopf jeder Seite; leer bei der Standardfarbe */
    public static function css(string $hex): string
    {
        if (!self::valid($hex) || self::DEFAULT === $hex) {
            return '';
        }
        $v = self::vars($hex);
        $decl = static fn (array $x) => implode(';', array_map(static fn ($k, $val) => $k.':'.$val, array_keys($x), $x));

        return ':root{'.$decl($v['light']).'}:root[data-theme="dark"]{'.$decl($v['dark']).'}';
    }

    public static function contrast(string $a, string $b): float
    {
        [$x, $y] = [self::luminance($a), self::luminance($b)];

        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }

    /** Schrift auf der Farbe: weiß, wenn lesbar, sonst fast schwarz */
    private static function onColor(string $hex): string
    {
        return self::contrast('#ffffff', $hex) >= 3.0 ? '#ffffff' : '#1f1e1c';
    }

    /** Helligkeit schrittweise ändern (-1 dunkler, 1 heller), bis der Kontrast reicht */
    private static function fit(string $hex, string $bg, float $min, int $dir): string
    {
        [$h, $s, $l] = self::hsl($hex);
        for ($i = 0; $i < 100 && self::contrast(self::fromHsl($h, $s, $l), $bg) < $min; ++$i) {
            $l = max(0.0, min(1.0, $l + 0.01 * $dir));
        }

        return self::fromHsl($h, $s, $l);
    }

    private static function shift(string $hex, float $by): string
    {
        [$h, $s, $l] = self::hsl($hex);

        return self::fromHsl($h, $s, max(0.0, min(1.0, $l + $by)));
    }

    /** Farbe mit Anteil $amount über den Hintergrund legen */
    private static function mix(string $hex, string $bg, float $amount): string
    {
        $a = self::rgb($hex);
        $b = self::rgb($bg);

        return self::hex(array_map(static fn ($x, $y) => $x * $amount + $y * (1 - $amount), $a, $b));
    }

    /** @return array{int, int, int} */
    private static function rgb(string $hex): array
    {
        return [(int) hexdec(substr($hex, 1, 2)), (int) hexdec(substr($hex, 3, 2)), (int) hexdec(substr($hex, 5, 2))];
    }

    /** @param array<int, float|int> $c */
    private static function hex(array $c): string
    {
        return '#'.implode('', array_map(static fn ($x) => str_pad(dechex((int) round(max(0, min(255, $x)))), 2, '0', STR_PAD_LEFT), $c));
    }

    private static function luminance(string $hex): float
    {
        $c = array_map(static function (int $v): float {
            $v /= 255;

            return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }, self::rgb($hex));

        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    }

    /** @return array{float, float, float} */
    private static function hsl(string $hex): array
    {
        [$r, $g, $b] = array_map(static fn ($v) => $v / 255, self::rgb($hex));
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $l = ($max + $min) / 2;
        if ($max === $min) {
            return [0.0, 0.0, $l];
        }
        $d = $max - $min;
        $s = $l > 0.5 ? $d / (2 - $max - $min) : $d / ($max + $min);
        $h = match ($max) {
            $r => ($g - $b) / $d + ($g < $b ? 6 : 0),
            $g => ($b - $r) / $d + 2,
            default => ($r - $g) / $d + 4,
        };

        return [$h / 6, $s, $l];
    }

    private static function fromHsl(float $h, float $s, float $l): string
    {
        if (0.0 === $s) {
            return self::hex([$l * 255, $l * 255, $l * 255]);
        }
        $q = $l < 0.5 ? $l * (1 + $s) : $l + $s - $l * $s;
        $p = 2 * $l - $q;
        $f = static function (float $t) use ($p, $q): float {
            $t = $t < 0 ? $t + 1 : ($t > 1 ? $t - 1 : $t);

            return match (true) {
                $t < 1 / 6 => $p + ($q - $p) * 6 * $t,
                $t < 1 / 2 => $q,
                $t < 2 / 3 => $p + ($q - $p) * (2 / 3 - $t) * 6,
                default => $p,
            };
        };

        return self::hex([$f($h + 1 / 3) * 255, $f($h) * 255, $f($h - 1 / 3) * 255]);
    }
}
