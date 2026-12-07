<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Verschlüsselt Geheimnisse (TOTP-Schlüssel, später Postfach-Zugangsdaten) mit libsodium.
 * Der Schlüssel liegt als Datei außerhalb der Datenbank (var/keys/app.key); die Datenbank allein reicht nicht zum Entschlüsseln.
 */
final class Crypto
{
    private static ?string $key = null;
    private static string $keyFile = '';

    public static function configure(string $keyFile): void
    {
        self::$keyFile = $keyFile;
        self::$key = null;
    }

    public static function keyExists(): bool
    {
        return is_file(self::$keyFile);
    }

    /** Legt den Schlüssel einmalig an (bei der Installation). */
    public static function createKey(): void
    {
        if (self::keyExists()) {
            return;
        }
        $dir = \dirname(self::$keyFile);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Schlüsselordner kann nicht angelegt werden.');
        }
        file_put_contents(self::$keyFile, sodium_bin2base64(sodium_crypto_secretbox_keygen(), SODIUM_BASE64_VARIANT_ORIGINAL));
        chmod(self::$keyFile, 0600);
    }

    public static function encrypt(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return sodium_bin2base64($nonce.sodium_crypto_secretbox($plain, $nonce, self::key()), SODIUM_BASE64_VARIANT_ORIGINAL);
    }

    public static function decrypt(string $cipher): string
    {
        $raw = sodium_base642bin($cipher, SODIUM_BASE64_VARIANT_ORIGINAL);
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, self::key());
        if (false === $plain) {
            throw new \RuntimeException('Entschlüsseln fehlgeschlagen.');
        }

        return $plain;
    }

    private static function key(): string
    {
        if (null === self::$key) {
            if (!self::keyExists()) {
                throw new \RuntimeException('Schlüsseldatei fehlt.');
            }
            self::$key = sodium_base642bin(trim((string) file_get_contents(self::$keyFile)), SODIUM_BASE64_VARIANT_ORIGINAL);
        }

        return self::$key;
    }
}
