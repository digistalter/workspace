<?php

declare(strict_types=1);

namespace App\Mail;

/** Kodierte Kopfzeilen (=?utf-8?Q?…?=) in lesbaren Text umwandeln. */
final class Mime
{
    public static function decode(string $s): string
    {
        if (!str_contains($s, '=?')) {
            return $s;
        }
        $d = @iconv_mime_decode($s, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');

        return false === $d || '' === $d ? (mb_decode_mimeheader($s) ?: $s) : $d;
    }
}
