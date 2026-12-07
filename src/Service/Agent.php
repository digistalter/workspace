<?php

declare(strict_types=1);

namespace App\Service;

/** Macht aus der Browser-Kennung einen lesbaren Namen, z. B. „Firefox auf Linux“. */
final class Agent
{
    public static function label(string $ua): string
    {
        $b = match (true) {
            str_contains($ua, 'Firefox') => 'Firefox',
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'Chrome') => 'Chrome',
            str_contains($ua, 'Safari') => 'Safari',
            default => 'Browser',
        };
        $o = match (true) {
            str_contains($ua, 'iPhone') => 'iPhone',
            str_contains($ua, 'iPad') => 'iPad',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Mac OS') => 'Mac',
            str_contains($ua, 'Linux') => 'Linux',
            default => 'unbekanntem Gerät',
        };

        return $b.' auf '.$o;
    }

    public static function mobile(string $ua): bool
    {
        return (bool) preg_match('/iPhone|Android|iPad|Mobile/', $ua);
    }
}
