<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Mail\MailHistory;
use PHPUnit\Framework\TestCase;

final class MailHistoryTest extends TestCase
{
    public function testWorkspaceReplyWithNestedQuotesAndSignatures(): void
    {
        // Wie in der Praxis: fremdes Programm antwortet auf eine Mail aus dem Workspace, Firmenangaben ganz unten
        $html = '<div>Hallo Jana,<br><br>danke, die Nachricht ist angekommen.<br><br>Viele Grüße<br>Jana</div>'
            .'<div>Jana Beispiel · Beispiel Design &lt;jana@beispiel.example&gt; schrieb am Do., 3. Dez. 2026, 19:38:</div>'
            .'<blockquote>Nochmal eine Testnachricht<br><br>--<br>Viele Grüße<br><br>Jana Beispiel<br>Geschäftsführerin'
            .'<div>Am 03.12.2026 um 13:12 schrieb Jana Beispiel:</div><blockquote>Eine Testnachricht von Postfach A zu Postfach B.</blockquote></blockquote>'
            .'<div>Beispiel Design<br>Sitz: Musterstadt</div>';
        $out = MailHistory::html($html);

        self::assertStringContainsString('2 frühere Nachrichten', $out);
        self::assertSame(2, substr_count($out, 'class="ws-card"'));
        // Kopf: Name ohne Adresse, Datum
        self::assertStringContainsString('<b>Jana Beispiel · Beispiel Design</b><span class="ws-date">Do., 3. Dez. 2026, 19:38</span>', $out);
        self::assertStringContainsString('<span class="ws-date">03.12.2026 um 13:12</span>', $out);
        // Signatur der früheren Nachricht eingeklappt, Trennlinie entfernt
        self::assertStringContainsString('<details class="ws-qsig"><summary>Signatur</summary>Viele Grüße', $out);
        self::assertStringNotContainsString('--', $out);
        self::assertStringNotContainsString('<blockquote', $out);
        // Text der aktuellen Nachricht und Angaben danach bleiben vor dem Verlauf
        self::assertLessThan(strpos($out, 'ws-hist'), strpos($out, 'Sitz: Musterstadt'));
        self::assertLessThan(strpos($out, 'ws-hist'), strpos($out, 'danke, die Nachricht'));
    }

    public function testOwnSignatureIsSetApart(): void
    {
        $out = MailHistory::html('Hallo<br><br>--<br>Anna Beispiel<br>Telefon 123');

        self::assertStringContainsString('<div class="ws-sig">Anna Beispiel<br>Telefon 123</div>', $out);
        self::assertStringNotContainsString('ws-hist', $out);
    }

    public function testGmail(): void
    {
        $html = '<div dir="ltr">Passt, danke!</div><br><div class="gmail_quote gmail_quote_container"><div dir="ltr" class="gmail_attr">On Thu, Dec 3, 2026 at 7:38 PM Lena Berg &lt;lena@example.com&gt; wrote:<br></div>'
            .'<blockquote class="gmail_quote" style="margin:0px 0px 0px 0.8ex">Kannst du das prüfen?</blockquote></div>';
        $out = MailHistory::html($html);

        self::assertStringContainsString('1 frühere Nachricht', $out);
        self::assertStringContainsString('<b>Lena Berg</b><span class="ws-date">Thu, Dec 3, 2026 at 7:38 PM</span>', $out);
        self::assertStringContainsString('Kannst du das prüfen?', $out);
        self::assertStringNotContainsString('gmail_attr', $out);
    }

    public function testOutlook(): void
    {
        $html = '<div>Erledigt.</div><div id="appendonsend"></div><hr style="display:inline-block;width:98%">'
            .'<div id="divRplyFwdMsg"><b>Von:</b> Max Muster &lt;max@example.com&gt;<br><b>Gesendet:</b> Mittwoch, 2. Dezember 2026 10:15<br><b>An:</b> Team<br><b>Betreff:</b> Frage</div>'
            .'<div>Wer übernimmt das?</div>';
        $out = MailHistory::html($html);

        self::assertStringContainsString('<b>Max Muster</b><span class="ws-date">Mittwoch, 2. Dezember 2026 10:15</span>', $out);
        self::assertStringContainsString('Wer übernimmt das?</div></div></div></details>', $out);
        self::assertStringNotContainsString('<hr', $out);
    }

    public function testThunderbirdAndAppleMail(): void
    {
        $tb = MailHistory::html('<p>Gern.</p><div class="moz-cite-prefix">Am 01.12.26 um 09:00 schrieb Eva Klein:<br></div><blockquote type="cite">Termin am Freitag?</blockquote><pre class="moz-signature">Eva</pre>');
        self::assertStringContainsString('<b>Eva Klein</b><span class="ws-date">01.12.26 um 09:00</span>', $tb);

        $apple = MailHistory::html('<div>Ok</div><div><br><blockquote type="cite"><div>Am 30.11.2026 um 18:02 schrieb Tom Weber &lt;tom@example.com&gt;:</div><br><div>Hier die Unterlagen.</div></blockquote></div>');
        self::assertStringContainsString('1 frühere Nachricht', $apple);
        self::assertStringContainsString('Hier die Unterlagen.', $apple);
    }

    public function testInlineRepliesStayUntouched(): void
    {
        $html = '<div>Zu deinen Punkten:</div><blockquote>Punkt eins</blockquote><div>'.str_repeat('Meine ausführliche Antwort darauf. ', 50).'</div>';

        self::assertStringNotContainsString('ws-hist', MailHistory::html($html));
    }

    public function testPlainText(): void
    {
        $out = MailHistory::text("Danke!\n\n-- \nJan\n\nAm 01.12.2026 um 08:00 schrieb Ina Roth:\n> Hast du Zeit?\n> \n> > Ältere Frage");

        self::assertStringContainsString('2 frühere Nachrichten', $out);
        self::assertStringContainsString('<b>Ina Roth</b>', $out);
        self::assertStringContainsString('Hast du Zeit?', $out);
        self::assertStringContainsString('Ältere Frage', $out);
        self::assertStringContainsString('class="ws-sig"', $out);
        self::assertStringNotContainsString('&gt;', $out);
    }

    public function testMailCannotFakeOwnMarkup(): void
    {
        self::assertStringNotContainsString('class="ws-card"', MailHistory::html('<div class="ws-card">Hallo</div>'));
    }
}
