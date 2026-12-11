<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Zeichen des Workspace: ein Kalenderblatt vor einem Briefumschlag und zwei bunten Karten (Kontakte, Notizen)
 * auf vollflächigem blauem Grund. Feste Farben, unabhängig von der Farbe des Workspace. Die PNG-Fassungen liegen fertig
 * in public/app-icon: „any“ = abgerundetes Quadrat, „maskable“ = volle Fläche mit kleinerem Zeichen für Androids Zuschnitt,
 * „apple“ = volle Fläche, iOS rundet die Ecken selbst. Hier das Browser-Symbol als SVG.
 */
final class AppIcon
{
    /** Erhöhen, wenn sich das Zeichen ändert: neue Adressen, damit Geräte das neue Symbol laden */
    public const VERSION = 5;

    private const FAVICON = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1024 1024"><defs><linearGradient id="bg" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#5b9cf5"/><stop offset="1" stop-color="#2d63d8"/></linearGradient><linearGradient id="n" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#ffc35c"/><stop offset="1" stop-color="#f0a12c"/></linearGradient><linearGradient id="p" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#b48cff"/><stop offset="1" stop-color="#8a5fe6"/></linearGradient><linearGradient id="c" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#f6735f"/><stop offset="1" stop-color="#dc4a36"/></linearGradient><linearGradient id="w" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#ffffff"/><stop offset="1" stop-color="#f3f4f7"/></linearGradient><filter id="s" x="-30%" y="-30%" width="160%" height="170%"><feDropShadow dx="0" dy="14" stdDeviation="18" flood-color="#0b2a6b" flood-opacity="0.28"/></filter><filter id="b" x="-30%" y="-30%" width="160%" height="170%"><feDropShadow dx="0" dy="26" stdDeviation="30" flood-color="#0b2a6b" flood-opacity="0.38"/></filter><clipPath id="r"><rect width="1024" height="1024" rx="230"/></clipPath></defs><g clip-path="url(#r)"><rect width="1024" height="1024" fill="url(#bg)"/><g transform="translate(512 512) scale(1.04) translate(-512 -488)"><g filter="url(#s)"><rect x="300" y="160" width="430" height="470" rx="84" fill="url(#n)" transform="rotate(-14 515 405)"/><rect x="300" y="160" width="430" height="470" rx="84" fill="url(#p)" transform="rotate(-4 515 405)"/><g transform="rotate(8 515 405)"><rect x="300" y="160" width="430" height="470" rx="84" fill="url(#w)"/><path d="M370 236L515 340L660 236" fill="none" stroke="#9db5dc" stroke-width="18" stroke-linecap="round" stroke-linejoin="round"/></g></g><g filter="url(#b)"><rect x="232" y="296" width="560" height="540" rx="96" fill="url(#w)"/><path d="M232 392A96 96 0 0 1 328 296H696A96 96 0 0 1 792 392V430H232Z" fill="url(#c)"/></g><rect x="302" y="506" width="84" height="84" rx="24" fill="#e9ecf2"/><rect x="414" y="506" width="84" height="84" rx="24" fill="#f2543d"/><rect x="526" y="506" width="84" height="84" rx="24" fill="#e9ecf2"/><rect x="638" y="506" width="84" height="84" rx="24" fill="#e9ecf2"/><rect x="302" y="622" width="84" height="84" rx="24" fill="#e9ecf2"/><rect x="414" y="622" width="84" height="84" rx="24" fill="#e9ecf2"/><rect x="526" y="622" width="84" height="84" rx="24" fill="#e9ecf2"/><rect x="638" y="622" width="84" height="84" rx="24" fill="#e9ecf2"/><path d="M384 250V340M640 250V340" stroke="#fff" stroke-width="48" stroke-linecap="round"/></g></g></svg>';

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
