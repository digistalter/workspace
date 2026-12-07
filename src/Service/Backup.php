<?php

declare(strict_types=1);

namespace App\Service;

use App\Install\InstallState;
use Doctrine\DBAL\Connection;

/**
 * Nächtliche Sicherung der Datenbank: als SQL, gepackt und verschlüsselt (eigener Schlüssel in var/keys).
 * Die letzten 30 Sicherungen bleiben, ältere werden gelöscht.
 */
final class Backup
{
    public const KEEP = 30;

    public function __construct(private readonly Connection $db, private readonly InstallState $state) {}

    public function run(): string
    {
        $dir = $this->state->backupDir();
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $sql = "-- Sicherung des Workspace, ".date('Y-m-d H:i')."\nSET FOREIGN_KEY_CHECKS=0;\n";
        foreach ($this->db->createSchemaManager()->listTableNames() as $table) {
            $q = $this->db->quoteSingleIdentifier($table);
            $create = $this->db->fetchNumeric('SHOW CREATE TABLE '.$q);
            $sql .= "\nDROP TABLE IF EXISTS $q;\n".$create[1].";\n";
            foreach ($this->db->iterateAssociative('SELECT * FROM '.$q) as $row) {
                $vals = array_map(fn ($v) => null === $v ? 'NULL' : $this->db->quote((string) $v), $row);
                $sql .= "INSERT INTO $q VALUES (".implode(',', $vals).");\n";
            }
        }
        $sql .= "SET FOREIGN_KEY_CHECKS=1;\n";
        $key = $this->key();
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $file = $dir.'/workspace-'.date('Y-m-d-Hi').'.sql.gz.enc';
        file_put_contents($file, $nonce.sodium_crypto_secretbox((string) gzencode($sql, 6), $nonce, $key));
        chmod($file, 0600);
        $this->prune($dir);

        return $file;
    }

    /** Entschlüsselt eine Sicherung zum Zurückspielen (per Befehl auf dem Server). */
    public function decrypt(string $file): string
    {
        $raw = (string) file_get_contents($file);
        $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $this->key());
        if (false === $plain) {
            throw new \RuntimeException('Sicherung lässt sich nicht entschlüsseln.');
        }

        return (string) gzdecode($plain);
    }

    /** @return list<string> */
    public function list(): array
    {
        $files = glob($this->state->backupDir().'/workspace-*.sql.gz.enc') ?: [];
        rsort($files);

        return $files;
    }

    private function prune(string $dir): void
    {
        foreach (\array_slice($this->list(), self::KEEP) as $old) {
            unlink($old);
        }
    }

    private function key(): string
    {
        $f = $this->state->keyDir().'/backup.key';
        if (!is_file($f)) {
            if (!is_dir($this->state->keyDir())) {
                mkdir($this->state->keyDir(), 0700, true);
            }
            file_put_contents($f, sodium_bin2base64(sodium_crypto_secretbox_keygen(), SODIUM_BASE64_VARIANT_ORIGINAL));
            chmod($f, 0600);
        }

        return sodium_base642bin(trim((string) file_get_contents($f)), SODIUM_BASE64_VARIANT_ORIGINAL);
    }
}
