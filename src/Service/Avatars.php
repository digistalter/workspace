<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\MailAccount;
use App\Entity\Member;
use App\Install\InstallState;

/**
 * Eigene Bilder der Personen. Der Browser schneidet das Bild quadratisch zu und schickt ein JPEG;
 * hier wird nur geprüft, ob es wirklich ein kleines JPEG ist. Abgelegt außerhalb von public/.
 */
final class Avatars
{
    public const MAX_BYTES = 400 * 1024;
    public const MAX_SIZE = 1024;

    public function __construct(private readonly InstallState $state) {}

    /** Personen: <id>.jpg, gemeinsame Postfächer: box-<id>.jpg */
    public function path(Member|MailAccount $m): string
    {
        return $this->state->avatarDir().'/'.($m instanceof MailAccount ? 'box-' : '').(int) $m->getId().'.jpg';
    }

    /** @throws \RuntimeException mit Text für die Oberfläche */
    public function save(Member|MailAccount $m, string $jpeg): void
    {
        if ('' === $jpeg || \strlen($jpeg) > self::MAX_BYTES) {
            throw new \RuntimeException('Das Bild ist zu groß.');
        }
        $info = @getimagesizefromstring($jpeg);
        if (false === $info || \IMAGETYPE_JPEG !== $info[2] || $info[0] < 16 || $info[1] < 16 || $info[0] > self::MAX_SIZE || $info[1] > self::MAX_SIZE || !str_starts_with($jpeg, "\xFF\xD8")) {
            throw new \RuntimeException('Dieses Bild lässt sich nicht verwenden.');
        }
        $dir = $this->state->avatarDir();
        if (!is_dir($dir) && !@mkdir($dir, 0o770, true) && !is_dir($dir)) {
            throw new \RuntimeException('Das Bild lässt sich nicht speichern.');
        }
        if (false === @file_put_contents($this->path($m), $jpeg)) {
            throw new \RuntimeException('Das Bild lässt sich nicht speichern.');
        }
        @chmod($this->path($m), 0o640);
        $m->setAvatar(bin2hex(random_bytes(4)));
    }

    public function remove(Member|MailAccount $m): void
    {
        @unlink($this->path($m));
        $m->setAvatar(null);
    }
}
