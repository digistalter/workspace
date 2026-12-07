<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Member;

final class NoteTest extends WorkspaceTestCase
{
    public function testPrivateSharedAndAllNotes(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $clara = $this->member('clara');

        $this->client->loginUser($anna);
        $n = $this->api('POST', '/api/notes', ['title' => 'Angebot', 'body' => 'Preise prüfen']);
        self::assertFalse($n['shared']);

        // Privat: niemand sonst sieht sie, auch nicht über die Adresse
        $this->client->loginUser($ben);
        self::assertSame([], $this->api('GET', '/api/notes'));
        $this->api('GET', '/api/notes/'.$n['id']);
        self::assertSame(404, $this->httpStatus());

        // Mit Ben geteilt: Ben sieht und bearbeitet, Clara nicht
        $this->client->loginUser($anna);
        $s = $this->api('PUT', '/api/notes/'.$n['id'].'/share', ['members' => [$ben->getId()]]);
        self::assertSame([$ben->getId()], $s['with']);
        $this->client->loginUser($ben);
        self::assertSame(['Angebot'], array_column($this->api('GET', '/api/notes'), 'title'));
        $r = $this->api('PATCH', '/api/notes/'.$n['id'], ['body' => '<p>Preise geprüft</p>', 'version' => $s['version']]);
        self::assertSame(200, $this->httpStatus());
        // Teilen und löschen darf nur Anna
        $this->api('PUT', '/api/notes/'.$n['id'].'/share', ['all' => true]);
        self::assertSame(403, $this->httpStatus());
        $this->api('DELETE', '/api/notes/'.$n['id']);
        self::assertSame(403, $this->httpStatus());
        $this->api('POST', '/api/notes/'.$n['id'].'/release');
        $this->client->loginUser($clara);
        self::assertSame([], $this->api('GET', '/api/notes'));

        // Für alle: auch Clara sieht sie, mit Bens Änderung
        $this->client->loginUser($anna);
        $this->api('PUT', '/api/notes/'.$n['id'].'/share', ['all' => true]);
        $this->client->loginUser($clara);
        $c = $this->api('GET', '/api/notes/'.$n['id']);
        self::assertSame('<p>Preise geprüft</p>', $c['body']);
        self::assertSame($r['version'], $c['version']);
        self::assertSame('Preise geprüft', $this->api('GET', '/api/notes/search?q=geprüft')[0]['preview']);

        // Wieder privat und gelöscht
        $this->client->loginUser($anna);
        $this->api('PUT', '/api/notes/'.$n['id'].'/share', ['all' => false, 'members' => []]);
        $this->client->loginUser($clara);
        self::assertSame([], $this->api('GET', '/api/notes'));
        $this->client->loginUser($anna);
        $this->api('DELETE', '/api/notes/'.$n['id']);
        self::assertSame([], $this->api('GET', '/api/notes'));
    }

    public function testNotesPageLoads(): void
    {
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        $this->client->request('GET', '/notizen');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#app');
    }

    public function testNobodyOverwritesSomeoneWhoIsWriting(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->client->loginUser($anna);
        $n = $this->api('POST', '/api/notes', ['title' => 'Plan']);
        $n = $this->api('PUT', '/api/notes/'.$n['id'].'/share', ['all' => true]);

        $this->client->loginUser($ben);
        $b = $this->api('PATCH', '/api/notes/'.$n['id'], ['body' => 'Ben schreibt', 'version' => $n['version']]);

        // Anna sieht die Sperre und kann nicht dazwischenschreiben
        $this->client->loginUser($anna);
        self::assertSame('Ben', $this->api('GET', '/api/notes/'.$n['id'])['editing']['name']);
        $r = $this->api('PATCH', '/api/notes/'.$n['id'], ['body' => 'Anna', 'version' => $b['version']]);
        self::assertSame(409, $this->httpStatus());
        self::assertStringContainsString('Ben schreibt gerade', $r['error']);
        self::assertSame('<p>Ben schreibt</p>', $r['note']['body']);

        // Ben ist fertig: Anna schreibt weiter, ein veralteter Stand wird abgelehnt
        $this->client->loginUser($ben);
        $this->api('POST', '/api/notes/'.$n['id'].'/release');
        $this->client->loginUser($anna);
        $this->api('PATCH', '/api/notes/'.$n['id'], ['body' => 'Anna', 'version' => $n['version']]);
        self::assertSame(409, $this->httpStatus());
        $this->api('PATCH', '/api/notes/'.$n['id'], ['body' => 'Ben schreibt, Anna ergänzt', 'version' => $b['version']]);
        self::assertSame(200, $this->httpStatus());
    }

    public function testFormattingIsCleanedAndImagesStayPrivate(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->client->loginUser($anna);
        $n = $this->api('POST', '/api/notes', ['title' => 'Format']);

        // Eigenes Bild hochladen
        $this->api('POST', '/api/notes/'.$n['id'].'/images', ['image' => 'data:image/png;base64,'.base64_encode('<?php echo 1;')]);
        self::assertSame(422, $this->httpStatus());
        $img = $this->api('POST', '/api/notes/'.$n['id'].'/images', ['image' => 'data:image/jpeg;base64,'.base64_encode((string) file_get_contents(__DIR__.'/../fixtures/avatar.jpg'))]);
        self::assertMatchesRegularExpression('#^/api/notes/\d+/images/[a-f0-9]{24}\.jpg$#', $img['src']);

        $html = '<h2 onclick="x()">Titel</h2><p><strong>fett</strong> <em>kursiv</em> <u>unter</u> <a href="javascript:alert(1)">böse</a> <a href="https://example.org">gut</a></p>'
            .'<script>alert(1)</script><ul><li><p>eins</p></li></ul><table><tbody><tr><th colspan="2" style="color:red"><p>A</p></th></tr><tr><td><p>B</p></td><td><p>C</p></td></tr></tbody></table>'
            .'<img src="'.$img['src'].'" alt="Foto"><img src="https://tracker.example/pixel.gif"><img src="/api/notes/999/images/aaaaaaaaaaaaaaaaaaaaaaaa.jpg"><iframe src="https://example.org"></iframe>';
        $this->api('PATCH', '/api/notes/'.$n['id'], ['body' => $html, 'version' => $n['version']]);
        $body = $this->api('GET', '/api/notes/'.$n['id'])['body'];
        foreach (['<h2>Titel</h2>', '<strong>fett</strong>', '<em>kursiv</em>', '<u>unter</u>', 'href="https://example.org"', '<li>', '<th colspan="2">', $img['src']] as $keep) {
            self::assertStringContainsString($keep, $body);
        }
        foreach (['onclick', 'javascript:', '<script', 'tracker.example', '/notes/999/', '<iframe', 'style='] as $gone) {
            self::assertStringNotContainsString($gone, $body);
        }
        self::assertStringStartsWith('Titel fett kursiv unter', $this->api('GET', '/api/notes')[0]['preview']);

        // Das Bild sieht nur, wer die Notiz sieht
        $this->client->request('GET', $img['src']);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/jpeg');
        $this->client->loginUser($ben);
        $this->client->request('GET', $img['src']);
        self::assertResponseStatusCodeSame(404);
        $this->client->loginUser($anna);
        $this->api('PUT', '/api/notes/'.$n['id'].'/share', ['members' => [$ben->getId()]]);
        $this->client->loginUser($ben);
        $this->client->request('GET', $img['src']);
        self::assertResponseIsSuccessful();
    }

    public function testOldPlainNotesBecomeParagraphs(): void
    {
        self::assertSame('<p>Zeile 1</p><p>a &lt; b</p>', \App\Notes\NoteContent::html("Zeile 1\na < b"));
        self::assertSame('Zeile 1 a < b', \App\Notes\NoteContent::text("Zeile 1\na < b"));
    }
}
