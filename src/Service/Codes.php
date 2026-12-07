<?php

declare(strict_types=1);

namespace App\Service;

/** Zufällige, gut lesbare Codes (ohne leicht verwechselbare Zeichen wie 0/O, 1/I). */
final class Codes
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public static function block(int $len): string
    {
        $s = '';
        for ($i = 0; $i < $len; ++$i) {
            $s .= self::ALPHABET[random_int(0, \strlen(self::ALPHABET) - 1)];
        }

        return $s;
    }

    public static function installCode(): string { return self::block(4).'-'.self::block(4); }

    /** @return list<string> */
    public static function backupCodes(int $n = 10): array
    {
        $c = [];
        for ($i = 0; $i < $n; ++$i) {
            $c[] = self::block(4).'-'.self::block(4);
        }

        return $c;
    }

    /** Token für Einladungslinks */
    public static function token(): string { return rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '='); }
}
