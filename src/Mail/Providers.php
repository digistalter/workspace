<?php

declare(strict_types=1);

namespace App\Mail;

/** Bekannte Anbieter: Server werden automatisch eingetragen. Microsoft-Konten verlangen eine Anmeldung, die der Workspace nicht unterstützt. */
final class Providers
{
    /** @return array{name: string, imap: array{0: string, 1: int, 2: string}, smtp: array{0: string, 1: int, 2: string}, appPassword: bool, refused?: bool}|null */
    public static function detect(string $address): ?array
    {
        $domain = mb_strtolower(substr((string) strrchr($address, '@'), 1));
        $p = [
            'gmail.com' => ['Gmail', ['imap.gmail.com', 993, 'ssl'], ['smtp.gmail.com', 465, 'ssl'], true],
            'googlemail.com' => ['Gmail', ['imap.gmail.com', 993, 'ssl'], ['smtp.gmail.com', 465, 'ssl'], true],
            'gmx.de' => ['GMX', ['imap.gmx.net', 993, 'ssl'], ['mail.gmx.net', 465, 'ssl'], false],
            'gmx.net' => ['GMX', ['imap.gmx.net', 993, 'ssl'], ['mail.gmx.net', 465, 'ssl'], false],
            'web.de' => ['WEB.DE', ['imap.web.de', 993, 'ssl'], ['smtp.web.de', 587, 'starttls'], false],
            't-online.de' => ['Telekom', ['secureimap.t-online.de', 993, 'ssl'], ['securesmtp.t-online.de', 465, 'ssl'], false],
            'icloud.com' => ['iCloud', ['imap.mail.me.com', 993, 'ssl'], ['smtp.mail.me.com', 587, 'starttls'], true],
            'me.com' => ['iCloud', ['imap.mail.me.com', 993, 'ssl'], ['smtp.mail.me.com', 587, 'starttls'], true],
            'yahoo.com' => ['Yahoo', ['imap.mail.yahoo.com', 993, 'ssl'], ['smtp.mail.yahoo.com', 465, 'ssl'], true],
            'yahoo.de' => ['Yahoo', ['imap.mail.yahoo.com', 993, 'ssl'], ['smtp.mail.yahoo.com', 465, 'ssl'], true],
            'posteo.de' => ['Posteo', ['posteo.de', 993, 'ssl'], ['posteo.de', 465, 'ssl'], false],
            'mailbox.org' => ['mailbox.org', ['imap.mailbox.org', 993, 'ssl'], ['smtp.mailbox.org', 465, 'ssl'], false],
        ];
        if (\in_array($domain, ['outlook.com', 'outlook.de', 'hotmail.com', 'hotmail.de', 'live.com', 'live.de', 'msn.com'], true)) {
            return ['name' => 'Microsoft', 'imap' => ['outlook.office365.com', 993, 'ssl'], 'smtp' => ['smtp.office365.com', 587, 'starttls'], 'appPassword' => false, 'refused' => true];
        }
        if (!isset($p[$domain])) {
            return null;
        }
        [$name, $imap, $smtp, $app] = $p[$domain];

        return ['name' => $name, 'imap' => $imap, 'smtp' => $smtp, 'appPassword' => $app];
    }
}
