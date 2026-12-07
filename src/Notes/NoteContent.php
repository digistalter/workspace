<?php

declare(strict_types=1);

namespace App\Notes;

use App\Entity\Note;
use App\Install\InstallState;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Inhalt einer Notiz: nur die Formatierungen der Werkzeugleiste (Überschriften, Fett, Kursiv, Unterstrichen,
 * Aufzählungen, Links, eigene Bilder, Tabellen). Alles andere entfernt der Server, auch wenn es jemand direkt schickt.
 * Bilder liegen außerhalb von public/ und sind nur für Personen abrufbar, die die Notiz sehen.
 */
final class NoteContent
{
    public const MAX_IMAGE = 8 * 1024 * 1024;
    private const TYPES = [\IMAGETYPE_JPEG => 'jpg', \IMAGETYPE_PNG => 'png', \IMAGETYPE_GIF => 'gif', \IMAGETYPE_WEBP => 'webp'];
    public const MIME = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp'];

    private HtmlSanitizer $sanitizer;

    public function __construct(private readonly InstallState $state)
    {
        $cfg = (new HtmlSanitizerConfig())
            ->allowLinkSchemes(['https', 'http', 'mailto'])
            ->allowRelativeMedias()->allowMediaSchemes([])
            ->withMaxInputLength(2_000_000);
        foreach (['p', 'br', 'h2', 'h3', 'strong', 'b', 'em', 'i', 'u', 's', 'ul', 'ol', 'li', 'blockquote', 'table', 'thead', 'tbody', 'tr', 'colgroup', 'col'] as $el) {
            $cfg = $cfg->allowElement($el);
        }
        $cfg = $cfg->allowElement('a', ['href'])->allowElement('img', ['src', 'alt'])
            ->allowElement('th', ['colspan', 'rowspan'])->allowElement('td', ['colspan', 'rowspan'])
            ->forceAttribute('a', 'rel', 'noopener noreferrer')->forceAttribute('a', 'target', '_blank');
        $this->sanitizer = new HtmlSanitizer($cfg);
    }

    /** Bereinigen; Bilder nur aus dieser Notiz */
    public function clean(string $html, Note $n): string
    {
        $clean = $this->sanitizer->sanitize($html);
        $own = '#^/api/notes/'.(int) $n->getId().'/images/[a-f0-9]{24}\.(jpg|png|gif|webp)$#';

        return (string) preg_replace_callback('#<img\b[^>]*>#i', static function (array $m) use ($own): string {
            return preg_match('#\ssrc="([^"]*)"#', $m[0], $s) && preg_match($own, html_entity_decode($s[1])) ? $m[0] : '';
        }, $clean);
    }

    /** Frühere Notizen ohne Formatierung als Absätze */
    public static function html(string $body): string
    {
        if ('' === $body || str_starts_with(ltrim($body), '<')) {
            return $body;
        }

        return implode('', array_map(static fn ($l) => '<p>'.htmlspecialchars($l, \ENT_QUOTES).'</p>', preg_split('/\R/', $body) ?: []));
    }

    /** Reiner Text für Liste, Vorschau und Suche */
    public static function text(string $body): string
    {
        $t = (string) preg_replace('#<(/p|br|/h[23]|/li|/td|/th|/tr)\b[^>]*>#i', ' ', self::html($body));

        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($t), \ENT_QUOTES | \ENT_HTML5)));
    }

    public function dir(Note $n): string
    {
        return $this->state->noteImageDir().'/'.(int) $n->getId();
    }

    /** @return string Adresse des gespeicherten Bildes */
    public function saveImage(Note $n, string $bytes): string
    {
        if ('' === $bytes || \strlen($bytes) > self::MAX_IMAGE) {
            throw new \RuntimeException('Das Bild ist größer als 8 MB.');
        }
        $info = @getimagesizefromstring($bytes);
        $ext = false !== $info ? (self::TYPES[$info[2]] ?? null) : null;
        if (null === $ext || $info[0] < 1 || $info[1] < 1 || $info[0] > 8000 || $info[1] > 8000) {
            throw new \RuntimeException('Dieses Bild lässt sich nicht verwenden. Möglich sind JPEG, PNG, GIF und WebP.');
        }
        $dir = $this->dir($n);
        if (!is_dir($dir) && !@mkdir($dir, 0o770, true) && !is_dir($dir)) {
            throw new \RuntimeException('Das Bild lässt sich nicht speichern.');
        }
        $name = bin2hex(random_bytes(12)).'.'.$ext;
        if (false === @file_put_contents($dir.'/'.$name, $bytes)) {
            throw new \RuntimeException('Das Bild lässt sich nicht speichern.');
        }
        @chmod($dir.'/'.$name, 0o640);

        return '/api/notes/'.(int) $n->getId().'/images/'.$name;
    }

    public function imagePath(Note $n, string $name): ?string
    {
        $p = $this->dir($n).'/'.$name;

        return preg_match('#^[a-f0-9]{24}\.(jpg|png|gif|webp)$#', $name) && is_file($p) ? $p : null;
    }

    public function removeImages(Note $n): void
    {
        foreach (glob($this->dir($n).'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir($n));
    }

    /** Bilder, die nicht mehr im Text stehen und älter als einen Tag sind, löschen (Cronjob) */
    public function prune(Note $n): int
    {
        $gone = 0;
        foreach (glob($this->dir($n).'/*') ?: [] as $f) {
            if (!str_contains($n->getBody(), '/images/'.basename($f)) && filemtime($f) < time() - 86400) {
                @unlink($f);
                ++$gone;
            }
        }

        return $gone;
    }
}
