<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Zeichen des Workspace: ein Kalenderblatt vor einem Briefumschlag und zwei bunten Karten (Kontakte, Notizen).
 * Feste Farben, unabhängig von der Farbe des Workspace. Die PNG-Fassungen liegen fertig in public/app-icon:
 * „any“ = abgerundetes Quadrat mit transparentem Rand, „maskable“ = volle Fläche mit Rand für Androids Zuschnitt,
 * „apple“ = volle Fläche, iOS rundet die Ecken selbst. Hier das Browser-Symbol als SVG; sein Grund folgt Hell/Dunkel des Browsers.
 */
final class AppIcon
{
    /** Erhöhen, wenn sich das Zeichen ändert: neue Adressen, damit Geräte das neue Symbol laden */
    public const VERSION = 4;

    private const FAVICON = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1024 1024"><defs><style>.b0{stop-color:#ffffff}.b1{stop-color:#ffffff}@media (prefers-color-scheme:dark){.b0{stop-color:#4a4946}.b1{stop-color:#302f2d}}</style><linearGradient id="bg" x1="0" y1="0" x2="0" y2="1"><stop offset="0" class="b0"/><stop offset="1" class="b1"/></linearGradient><linearGradient id="n" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#f7b347"/><stop offset="1" stop-color="#d89120"/></linearGradient><linearGradient id="p" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#9e76f7"/><stop offset="1" stop-color="#7a51d8"/></linearGradient><linearGradient id="m" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#5099ea"/><stop offset="1" stop-color="#2976ca"/></linearGradient><filter id="s" x="-30%" y="-30%" width="160%" height="170%"><feDropShadow dx="0" dy="16" stdDeviation="20" flood-color="#1c1b19" flood-opacity="0.2"/></filter><linearGradient id="c" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#f46f5c"/><stop offset="1" stop-color="#d54a36"/></linearGradient><linearGradient id="w" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#ffffff"/><stop offset="1" stop-color="#f5f5f5"/></linearGradient><filter id="b" x="-30%" y="-30%" width="160%" height="170%"><feDropShadow dx="0" dy="26" stdDeviation="30" flood-color="#1c1b19" flood-opacity="0.26"/></filter><clipPath id="r"><rect x="32" y="32" width="960" height="960" rx="224"/></clipPath></defs><g clip-path="url(#r)"><rect width="1024" height="1024" fill="url(#bg)"/><g transform="translate(512 512) scale(1.12) translate(-512 -512)"><g filter="url(#s)"><rect x="300" y="170" width="430" height="470" rx="84" fill="url(#n)" transform="rotate(-14 515 405)"/><rect x="300" y="170" width="430" height="470" rx="84" fill="url(#p)" transform="rotate(-4 515 405)"/><g transform="rotate(8 515 405)"><rect x="300" y="170" width="430" height="470" rx="84" fill="url(#m)"/><rect x="360" y="212" width="310" height="214" rx="26" fill="url(#w)"/><path d="M372 226L515 330L658 226" fill="none" stroke="#c3cfdd" stroke-width="16" stroke-linecap="round" stroke-linejoin="round"/></g></g><g filter="url(#b)"><rect x="232" y="296" width="560" height="540" rx="96" fill="url(#w)"/><path d="M232 392A96 96 0 0 1 328 296H696A96 96 0 0 1 792 392V430H232Z" fill="url(#c)"/></g><rect x="302" y="506" width="84" height="84" rx="24" fill="#efebe5"/><rect x="302" y="622" width="84" height="84" rx="24" fill="#efebe5"/><rect x="414" y="506" width="84" height="84" rx="24" fill="#f2543d"/><rect x="414" y="622" width="84" height="84" rx="24" fill="#efebe5"/><rect x="526" y="506" width="84" height="84" rx="24" fill="#efebe5"/><rect x="526" y="622" width="84" height="84" rx="24" fill="#efebe5"/><rect x="638" y="506" width="84" height="84" rx="24" fill="#efebe5"/><rect x="638" y="622" width="84" height="84" rx="24" fill="#efebe5"/><path d="M384 250V340M640 250V340" stroke="#fff" stroke-width="48" stroke-linecap="round"/></g></g></svg>';

    /** Browser-Symbol als data-Adresse */
    public static function favicon(): string
    {
        return 'data:image/svg+xml,'.rawurlencode(self::FAVICON);
    }

    /** Adresse einer PNG-Fassung */
    public static function png(string $kind, int $size): string
    {
        return '/app-icon/'.$kind.'-'.$size.'.png?v='.self::VERSION;
    }
}
