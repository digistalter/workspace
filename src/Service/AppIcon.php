<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Zeichen des Workspace: ein Ring mit Farbverlauf um eine Scheibe, auf weißem Grund, in der Farbe des Workspace.
 * Aus der Farbe entstehen der Verlauf des Rings (Farbton leicht gedreht) und die Abstufungen der Scheibe.
 * Fassungen: „any“ = abgerundetes Quadrat mit transparenten Ecken, „maskable“ = volle Fläche mit kleinerem Zeichen
 * für Androids Zuschnitt, „apple“ = volle Fläche, iOS rundet die Ecken selbst. Das Browser-Symbol ist ein SVG,
 * die PNG-Fassungen werden ohne Bildbibliothek berechnet und zwischengespeichert.
 */
final class AppIcon
{
    /** Erhöhen, wenn sich das Zeichen ändert: neue Adressen, damit Geräte das neue Symbol laden */
    public const VERSION = 6;
    public const KINDS = ['any', 'maskable', 'apple'];
    public const SIZES = [180, 192, 512];

    // Maße auf einer Fläche von 1024
    private const TILE = 32;
    private const TILE_R = 224;
    private const RING_OUT = 330;
    private const RING_IN = 232;
    private const DISC = 172;
    private const DISC_1 = 126;
    private const DISC_2 = 82;
    private const SHINE_Y = 392;
    private const SHINE_R = 168;

    /** Browser-Symbol als data-Adresse */
    public static function favicon(string $accent = Theme::DEFAULT): string
    {
        return 'data:image/svg+xml,'.rawurlencode(self::svg($accent));
    }

    /** Adresse einer PNG-Fassung; die Farbe gehört dazu, damit Geräte nach einem Wechsel neu laden */
    public static function png(string $kind, int $size, string $accent = Theme::DEFAULT): string
    {
        return '/app-symbol/'.$kind.'-'.$size.'.png?v='.self::VERSION.'&c='.ltrim(self::accent($accent), '#');
    }

    public static function svg(string $accent = Theme::DEFAULT): string
    {
        $c = self::palette($accent);
        $hex = static fn (array $x) => \sprintf('#%02x%02x%02x', ...array_map(static fn ($v) => (int) round($v), $x));
        $mid = (self::RING_OUT + self::RING_IN) / 2;
        $w = self::RING_OUT - self::RING_IN;

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1024 1024"><defs>'
            .'<linearGradient id="g" x1="0.85" y1="0.15" x2="0.15" y2="0.85"><stop offset="0" stop-color="'.$hex($c['a']).'"/><stop offset="0.5" stop-color="'.$hex($c['m']).'"/><stop offset="1" stop-color="'.$hex($c['b']).'"/></linearGradient>'
            .'<clipPath id="d"><circle cx="512" cy="512" r="'.self::DISC.'"/></clipPath></defs>'
            .'<rect x="'.self::TILE.'" y="'.self::TILE.'" width="'.(1024 - 2 * self::TILE).'" height="'.(1024 - 2 * self::TILE).'" rx="'.self::TILE_R.'" fill="#fff"/>'
            .'<circle cx="512" cy="512" r="'.$mid.'" fill="none" stroke="url(#g)" stroke-width="'.$w.'"/>'
            .'<circle cx="512" cy="512" r="'.self::DISC.'" fill="'.$hex($c['d0']).'"/>'
            .'<circle cx="512" cy="512" r="'.self::DISC_1.'" fill="'.$hex($c['d1']).'"/>'
            .'<circle cx="512" cy="512" r="'.self::DISC_2.'" fill="'.$hex($c['d2']).'"/>'
            .'<circle cx="512" cy="'.self::SHINE_Y.'" r="'.self::SHINE_R.'" fill="#fff" fill-opacity="0.2" clip-path="url(#d)"/>'
            .'</svg>';
    }

    /** PNG-Fassung als Bytes */
    public static function render(string $kind, int $size, string $accent = Theme::DEFAULT): string
    {
        $c = self::palette($accent);
        $full = 'any' !== $kind;
        // maskable: Zeichen kleiner, damit es im runden Zuschnitt ganz bleibt
        $scale = 'maskable' === $kind ? 0.8 : 1.0;
        $k = 1024 / $size;
        $raw = '';
        for ($py = 0; $py < $size; ++$py) {
            $raw .= "\0";
            for ($px = 0; $px < $size; ++$px) {
                // Punkt auf der 1024er-Fläche, bezogen auf die Mitte
                $x = (($px + 0.5) * $k - 512) / $scale;
                $y = (($py + 0.5) * $k - 512) / $scale;
                $aa = $k / $scale;
                $d = sqrt($x * $x + $y * $y);
                // Grund: weiß, bei „any“ abgerundetes Quadrat
                $rgb = [255.0, 255.0, 255.0];
                $alpha = $full ? 1.0 : self::cover(self::roundRect(($px + 0.5) * $k - 512, ($py + 0.5) * $k - 512), $k);
                if ($alpha > 0) {
                    $t = max(0.0, min(1.0, 0.5 + ($x - $y) / (2 * 1.414 * self::RING_OUT)));
                    $ring = $t >= 0.5 ? self::mix($c['m'], $c['a'], ($t - 0.5) * 2) : self::mix($c['b'], $c['m'], $t * 2);
                    $rgb = self::over($rgb, $ring, self::cover(max($d - self::RING_OUT, self::RING_IN - $d), $aa));
                    $rgb = self::over($rgb, $c['d0'], self::cover($d - self::DISC, $aa));
                    $rgb = self::over($rgb, $c['d1'], self::cover($d - self::DISC_1, $aa));
                    $rgb = self::over($rgb, $c['d2'], self::cover($d - self::DISC_2, $aa));
                    $sy = $y + 512 - self::SHINE_Y;
                    $rgb = self::over($rgb, [255.0, 255.0, 255.0], 0.2 * self::cover(max($d - self::DISC, sqrt($x * $x + $sy * $sy) - self::SHINE_R), $aa));
                }
                $raw .= \chr((int) round($rgb[0])).\chr((int) round($rgb[1])).\chr((int) round($rgb[2])).\chr((int) round($alpha * 255));
            }
        }
        $chunk = static fn (string $type, string $data) => pack('N', \strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1a\n"
            .$chunk('IHDR', pack('NNCCCCC', $size, $size, 8, 6, 0, 0, 0))
            .$chunk('IDAT', (string) gzcompress($raw, 9))
            .$chunk('IEND', '');
    }

    private static function accent(string $accent): string
    {
        $accent = strtolower($accent);

        return Theme::valid($accent) ? $accent : Theme::DEFAULT;
    }

    /**
     * Farben aus der Workspace-Farbe: Ring von a (oben rechts, Farbton gedreht, heller) über m nach b (unten links, anders gedreht),
     * Scheibe d0 bis d2 von hell nach dunkel.
     *
     * @return array<string, array{float, float, float}>
     */
    private static function palette(string $accent): array
    {
        [$h, $s, $l] = self::hsl(self::accent($accent));
        $s = max($s, 0.45);
        $l = min(max($l, 0.42), 0.6);

        return [
            'a' => self::rgb($h + 28, min(1, $s + 0.1), min(0.72, $l + 0.1)),
            'm' => self::rgb($h, $s, $l),
            'b' => self::rgb($h - 34, $s, min(0.7, $l + 0.08)),
            'd0' => self::rgb($h + 8, $s, min(0.72, $l + 0.07)),
            'd1' => self::rgb($h + 4, $s, min(0.7, $l + 0.02)),
            'd2' => self::rgb($h, $s, max(0.2, $l - 0.04)),
        ];
    }

    /** Abstand zum Rand des abgerundeten Quadrats (negativ = innen), Punkt bezogen auf die Mitte */
    private static function roundRect(float $x, float $y): float
    {
        $half = 512 - self::TILE - self::TILE_R;
        $qx = abs($x) - $half;
        $qy = abs($y) - $half;

        return sqrt(max($qx, 0) ** 2 + max($qy, 0) ** 2) + min(max($qx, $qy), 0) - self::TILE_R;
    }

    /** Deckung eines Pixels aus dem Abstand zur Kante (weiche Kanten) */
    private static function cover(float $dist, float $pixel): float
    {
        return max(0.0, min(1.0, 0.5 - $dist / $pixel));
    }

    /**
     * @param array{float, float, float} $a
     * @param array{float, float, float} $b
     *
     * @return array{float, float, float}
     */
    private static function mix(array $a, array $b, float $t): array
    {
        return [$a[0] + ($b[0] - $a[0]) * $t, $a[1] + ($b[1] - $a[1]) * $t, $a[2] + ($b[2] - $a[2]) * $t];
    }

    /**
     * @param array{float, float, float} $base
     * @param array{float, float, float} $top
     *
     * @return array{float, float, float}
     */
    private static function over(array $base, array $top, float $alpha): array
    {
        return $alpha <= 0 ? $base : self::mix($base, $top, $alpha);
    }

    /** @return array{float, float, float} */
    private static function hsl(string $hex): array
    {
        [$r, $g, $b] = array_map(static fn ($p) => hexdec($p) / 255, str_split(substr($hex, 1), 2));
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $l = ($max + $min) / 2;
        if ($max === $min) {
            return [0.0, 0.0, $l];
        }
        $dd = $max - $min;
        $s = $l > 0.5 ? $dd / (2 - $max - $min) : $dd / ($max + $min);
        $h = match ($max) {
            $r => fmod(($g - $b) / $dd + 6, 6),
            $g => ($b - $r) / $dd + 2,
            default => ($r - $g) / $dd + 4,
        };

        return [$h * 60, $s, $l];
    }

    /** @return array{float, float, float} */
    private static function rgb(float $h, float $s, float $l): array
    {
        $h = fmod(fmod($h, 360) + 360, 360) / 360;
        $q = $l < 0.5 ? $l * (1 + $s) : $l + $s - $l * $s;
        $p = 2 * $l - $q;
        $f = static function (float $t) use ($p, $q): float {
            $t = fmod($t + 1, 1);

            return 255 * match (true) {
                $t < 1 / 6 => $p + ($q - $p) * 6 * $t,
                $t < 1 / 2 => $q,
                $t < 2 / 3 => $p + ($q - $p) * (2 / 3 - $t) * 6,
                default => $p,
            };
        };

        return [$f($h + 1 / 3), $f($h), $f($h - 1 / 3)];
    }
}
