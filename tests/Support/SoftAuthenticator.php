<?php

declare(strict_types=1);

namespace App\Tests\Support;

/** Software-Passkey für Tests: erzeugt echte WebAuthn-Antworten mit einem P-256-Schlüssel. */
final class SoftAuthenticator
{
    private \OpenSSLAsymmetricKey $key;
    private string $credId;
    private int $counter = 0;

    public function __construct(private readonly string $origin = 'http://localhost')
    {
        $this->key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']) ?: throw new \RuntimeException('openssl');
        $this->credId = random_bytes(16);
    }

    /** @param array<string, mixed> $o */
    public function create(array $o): array
    {
        $ec = openssl_pkey_get_details($this->key)['ec'];
        $cose = self::map([[1, 2], [3, -7], [-1, 1], [-2, self::bytes(str_pad($ec['x'], 32, "\0", STR_PAD_LEFT))], [-3, self::bytes(str_pad($ec['y'], 32, "\0", STR_PAD_LEFT))]]);
        $auth = hash('sha256', $o['rp']['id'], true)."\x45".pack('N', 0).str_repeat("\0", 16).pack('n', \strlen($this->credId)).$this->credId.$cose;
        $att = self::map([[self::text('fmt'), self::text('none')], [self::text('attStmt'), self::map([])], [self::text('authData'), self::bytes($auth)]]);
        $cd = json_encode(['type' => 'webauthn.create', 'challenge' => $o['challenge'], 'origin' => $this->origin, 'crossOrigin' => false]);

        return ['id' => self::b64($this->credId), 'rawId' => self::b64($this->credId), 'type' => 'public-key',
            'response' => ['clientDataJSON' => self::b64((string) $cd), 'attestationObject' => self::b64($att), 'transports' => ['internal']]];
    }

    /** @param array<string, mixed> $o */
    public function get(array $o, string $userHandle): array
    {
        $auth = hash('sha256', (string) $o['rpId'], true)."\x05".pack('N', ++$this->counter);
        $cd = (string) json_encode(['type' => 'webauthn.get', 'challenge' => $o['challenge'], 'origin' => $this->origin, 'crossOrigin' => false]);
        openssl_sign($auth.hash('sha256', $cd, true), $sig, $this->key, OPENSSL_ALGO_SHA256);

        return ['id' => self::b64($this->credId), 'rawId' => self::b64($this->credId), 'type' => 'public-key',
            'response' => ['clientDataJSON' => self::b64($cd), 'authenticatorData' => self::b64($auth), 'signature' => self::b64($sig), 'userHandle' => self::b64($userHandle)]];
    }

    private static function b64(string $b): string { return rtrim(strtr(base64_encode($b), '+/', '-_'), '='); }

    // ---- kleines CBOR ----
    private static function head(int $major, int $n): string
    {
        return match (true) {
            $n < 24 => \chr(($major << 5) | $n),
            $n < 256 => \chr(($major << 5) | 24).\chr($n),
            $n < 65536 => \chr(($major << 5) | 25).pack('n', $n),
            default => \chr(($major << 5) | 26).pack('N', $n),
        };
    }
    private static function int(int $i): string { return $i >= 0 ? self::head(0, $i) : self::head(1, -1 - $i); }
    private static function bytes(string $b): string { return self::head(2, \strlen($b)).$b; }
    private static function text(string $t): string { return self::head(3, \strlen($t)).$t; }
    /** @param list<array{0: int|string, 1: int|string}> $pairs (Strings sind schon kodiert) */
    private static function map(array $pairs): string
    {
        $out = self::head(5, \count($pairs));
        foreach ($pairs as [$k, $v]) {
            $out .= (\is_int($k) ? self::int($k) : $k).(\is_int($v) ? self::int($v) : $v);
        }

        return $out;
    }
}
