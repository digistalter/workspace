<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Member;

final class TaskTest extends WorkspaceTestCase
{
    /** @return array<string, mixed>|null */
    private function find(int $id): ?array
    {
        foreach ($this->api('GET', '/api/tasks') as $t) {
            if ($t['id'] === $id) {
                return $t;
            }
        }

        return null;
    }

    public function testAssignAndVisibility(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $clara = $this->member('clara');
        $this->client->loginUser($anna);
        $due = (new \DateTimeImmutable('+3 days'))->format('Y-m-d');
        $t = $this->api('POST', '/api/tasks', ['title' => 'Messestand', 'mode' => 'due', 'due' => $due, 'assignee' => $ben->getId(),
            'items' => [['t' => 'Aufbau'], ['t' => 'Flyer', 'who' => $clara->getId()], ['t' => '', 'who' => null]]]);
        self::assertSame(200, $this->httpStatus());
        self::assertSame([$anna->getId(), $ben->getId(), $due], [$t['owner'], $t['assignee'], $t['due']]);
        self::assertSame(['Aufbau', 'Flyer'], array_column($t['items'], 't'));
        self::assertNull($t['unseen'], 'für die Vergebende nicht neu');

        // Ben: neu für ihn, steht in seinem Kalender als Fälligkeit
        $this->client->loginUser($ben);
        self::assertSame(['k' => 'new', 'by' => $anna->getId()], $this->find($t['id'])['unseen'] ?? null);
        $this->api('POST', '/api/tasks/'.$t['id'].'/seen');
        self::assertNull($this->find($t['id'])['unseen']);
        $cal = $this->api('GET', '/api/calendar?from='.(new \DateTimeImmutable('today'))->format('Y-m-d').'&to='.(new \DateTimeImmutable('+7 days'))->format('Y-m-d'));
        self::assertSame([[$t['id'], $due]], array_map(static fn ($d) => [$d['id'], $d['date']], $cal['todo']['due']));

        // Clara sieht sie über ihre Unteraufgabe (auch als neu), darf aber nichts ändern oder löschen
        $this->client->loginUser($clara);
        self::assertSame('new', $this->find($t['id'])['unseen']['k'] ?? null);
        $this->api('PATCH', '/api/tasks/'.$t['id'], ['title' => 'X']);
        self::assertSame(404, $this->httpStatus());
        $this->api('POST', '/api/tasks/'.$t['id'].'/check', ['index' => 1]);
        self::assertTrue($this->find($t['id'])['items'][1]['done']);

        // Eva ist nicht beteiligt
        $this->client->loginUser($this->member('eva'));
        self::assertNull($this->find($t['id']));
        $this->api('POST', '/api/tasks/'.$t['id'].'/check', ['index' => 0]);
        self::assertSame(404, $this->httpStatus());

        // Nur Anna darf löschen
        $this->client->loginUser($ben);
        $this->api('DELETE', '/api/tasks/'.$t['id']);
        self::assertSame(403, $this->httpStatus());
        $this->client->loginUser($anna);
        $this->api('DELETE', '/api/tasks/'.$t['id']);
        self::assertSame(200, $this->httpStatus());
        self::assertNull($this->find($t['id']));
    }

    public function testBlockChecksOnlyItsItems(): void
    {
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        $t = $this->api('POST', '/api/tasks', ['title' => 'Angebot', 'mode' => 'open', 'items' => [['t' => 'Preise'], ['t' => 'Text'], ['t' => 'Freigabe']]]);
        self::assertFalse($t['planned']);
        $day = (new \DateTimeImmutable('tomorrow'))->format('Y-m-d');
        $ev = $this->api('POST', '/api/events', ['kind' => 'task', 'taskId' => $t['id'], 'items' => [0, 1], 'start' => $day.'T09:00', 'end' => $day.'T10:00']);
        $t = $this->find($t['id']);
        self::assertTrue($t['planned']);
        self::assertSame([true, true, false], array_column($t['items'], 'planned'));
        self::assertSame($day.'T09:00', $t['next']);

        // Im Block alles abhaken: nur die beiden Unteraufgaben des Blocks
        $this->api('POST', '/api/events/'.$ev['id'].'/task', ['index' => 'all']);
        $t = $this->find($t['id']);
        self::assertSame([true, true, false], array_column($t['items'], 'done'));
        self::assertFalse($t['done']);
        $this->api('POST', '/api/tasks/'.$t['id'].'/check', ['index' => 2]);
        self::assertTrue($this->find($t['id'])['done']);

        // Löschen nimmt den Block mit
        $this->api('DELETE', '/api/tasks/'.$t['id']);
        $cal = $this->api('GET', '/api/calendar?from='.$day.'&to='.(new \DateTimeImmutable('+2 days'))->format('Y-m-d'));
        self::assertSame([], array_values(array_filter($cal['events'], static fn ($e) => $e['id'] === $ev['id'])));
    }

    public function testEffortOnTaskOrSumOfSteps(): void
    {
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        $t = $this->api('POST', '/api/tasks', ['title' => 'Angebot']);
        self::assertNull($t['spent']);
        $t = $this->api('PATCH', '/api/tasks/'.$t['id'], ['spent' => 90]);
        self::assertSame(90, $t['spent']);

        // Mit Schritten zählt deren Summe
        $t = $this->api('PATCH', '/api/tasks/'.$t['id'], ['items' => [['t' => 'Entwurf'], ['t' => 'Abstimmen']]]);
        self::assertSame([90, null], array_column($t['items'], 'min'), 'Der erste Schritt übernimmt den Aufwand');
        $t = $this->api('PATCH', '/api/tasks/'.$t['id'], ['items' => [['t' => 'Entwurf', 'min' => 45], ['t' => 'Abstimmen']]]);
        self::assertSame(45, $t['spent']);
        $t = $this->api('PATCH', '/api/tasks/'.$t['id'], ['items' => [['t' => 'Entwurf'], ['t' => 'Abstimmen', 'min' => 30]]]);
        self::assertSame(75, $t['spent'], 'Ohne Angabe bleibt die bisherige Zeit eines Schritts');
        self::assertSame([45, 30], array_column($t['items'], 'min'));
        $t = $this->api('PATCH', '/api/tasks/'.$t['id'], ['spent' => 10]);
        self::assertSame(75, $t['spent'], 'Mit Schritten gibt es keine eigene Zeit');

        // Aufwand trägt nur ein, wem die Aufgabe zugewiesen ist
        $ben = $this->member('ben');
        $g = $this->api('POST', '/api/tasks', ['title' => 'Prüfen', 'assignee' => $ben->getId()]);
        self::assertNull($this->api('PATCH', '/api/tasks/'.$g['id'], ['spent' => 30])['spent']);
        $this->client->loginUser($ben);
        self::assertSame(30, $this->api('PATCH', '/api/tasks/'.$g['id'], ['spent' => 30])['spent']);
    }

    public function testBlockWithoutTaskStaysEmpty(): void
    {
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        $day = (new \DateTimeImmutable('monday next week'))->format('Y-m-d');
        $ev = $this->api('POST', '/api/events', ['kind' => 'task', 'title' => 'Konzentriert arbeiten', 'start' => $day.'T09:00', 'end' => $day.'T10:00', 'tasks' => ['Belege', 'Rechnungen']]);
        $cal = $this->api('GET', '/api/calendar?from='.$day.'&to='.(new \DateTimeImmutable($day.' +1 day'))->format('Y-m-d'));
        $block = array_values(array_filter($cal['events'], static fn ($e) => $e['id'] === $ev['id']))[0];
        self::assertNull($block['taskId']);
        self::assertSame('Konzentriert arbeiten', $block['title']);
        // Aufgaben entstehen nicht aus Arbeitsblöcken
        self::assertSame([], array_values(array_filter($this->api('GET', '/api/tasks'), static fn ($t) => 'Konzentriert arbeiten' === $t['title'])));
    }

    public function testRoutineStartsFreshEachPeriod(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->client->loginUser($anna);
        // Routinen sind persönlich: Zuteilung an Ben wird ignoriert
        $t = $this->api('POST', '/api/tasks', ['title' => 'Belege', 'mode' => 'routine', 'rhythm' => 'weekly', 'rday' => 2, 'assignee' => $ben->getId(), 'items' => [['t' => 'Quittungen'], ['t' => 'Auszüge']]]);
        self::assertSame($anna->getId(), $t['assignee']);

        $mon = new \DateTimeImmutable('monday next week');
        $from = $mon->format('Y-m-d');
        $to = $mon->modify('+14 days')->format('Y-m-d');
        $cal = $this->api('GET', '/api/calendar?from='.$from.'&to='.$to);
        $days = array_column(array_filter($cal['todo']['routines'], static fn ($r) => $r['id'] === $t['id']), 'date');
        self::assertSame([$mon->modify('+2 days')->format('Y-m-d'), $mon->modify('+9 days')->format('Y-m-d')], array_values($days));

        // Erste Woche abhaken, zweite bleibt offen; nie überfällig
        $this->api('POST', '/api/tasks/'.$t['id'].'/check', ['index' => 'all', 'day' => $days[0]]);
        $cal = $this->api('GET', '/api/calendar?from='.$from.'&to='.$to);
        $r = array_values(array_filter($cal['todo']['routines'], static fn ($r) => $r['id'] === $t['id']));
        self::assertSame([true, false], array_column($r, 'done'));
        self::assertSame([true, true], array_column($r[0]['items'], 'done'));
        self::assertSame([false, false], array_column($r[1]['items'], 'done'));
        self::assertFalse($this->find($t['id'])['late']);

        // Ben sieht Annas Routine nicht
        $this->client->loginUser($ben);
        self::assertNull($this->find($t['id']));
    }

    public function testRightsAndNotices(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $clara = $this->member('clara');
        $this->client->loginUser($anna);
        $due = (new \DateTimeImmutable('+5 days'))->format('Y-m-d');
        $t = $this->api('POST', '/api/tasks', ['title' => 'Flyer', 'mode' => 'due', 'due' => $due, 'assignee' => $ben->getId(),
            'items' => [['t' => 'Text'], ['t' => 'Druck', 'who' => $clara->getId()]]]);
        $url = '/api/tasks/'.$t['id'];

        // Clara: nur ihre eigene Unteraufgabe
        $this->client->loginUser($clara);
        $this->api('POST', $url.'/check', ['index' => 0]);
        self::assertSame(403, $this->httpStatus());
        $this->api('POST', $url.'/check', ['index' => 'all']);
        self::assertSame(403, $this->httpStatus());
        $this->api('POST', $url.'/check', ['index' => 1]);
        self::assertSame(200, $this->httpStatus());

        // Anna speichert mit altem Stand: Claras Häkchen bleibt
        $this->client->loginUser($anna);
        $this->api('PATCH', $url, ['items' => [['t' => 'Text', 'done' => false], ['t' => 'Druck', 'who' => $clara->getId(), 'done' => false], ['t' => 'Versand']]]);
        self::assertSame([false, true, false], array_column($this->find($t['id'])['items'], 'done'));

        // Ben darf Unteraufgaben ändern, aber nicht Titel, Termin oder Zuteilung
        $this->client->loginUser($ben);
        $r = $this->api('PATCH', $url, ['title' => 'Anders', 'mode' => 'due', 'due' => '2030-01-01', 'assignee' => $clara->getId(), 'note' => 'Papier bestellt']);
        self::assertSame(['Flyer', $due, $ben->getId(), 'Papier bestellt'], [$r['title'], $r['due'], $r['assignee'], $r['note']]);
        self::assertFalse($r['canSchedule']);

        // Ben erledigt den Rest: Anna bekommt einen Hinweis
        $this->api('POST', $url.'/check', ['index' => 'all', 'done' => true]);
        $this->client->loginUser($anna);
        $news = array_values(array_filter($this->api('GET', '/api/tasks/news'), static fn ($n) => $n['id'] === $t['id']));
        self::assertSame([['done', 'Ben']], array_map(static fn ($n) => [$n['k'], $n['byName']], $news));
        $this->api('POST', $url.'/seen');
        self::assertSame([], array_values(array_filter($this->api('GET', '/api/tasks/news'), static fn ($n) => $n['id'] === $t['id'])));
    }

    public function testRemovingAPersonKeepsTheirTasks(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $clara = $this->member('clara');
        $this->client->loginUser($anna);
        $given = $this->api('POST', '/api/tasks', ['title' => 'Für Ben', 'mode' => 'open', 'assignee' => $ben->getId()]);
        $sub = $this->api('POST', '/api/tasks', ['title' => 'Mit Ben', 'mode' => 'open', 'items' => [['t' => 'Teil', 'who' => $ben->getId()]]]);
        $this->client->loginUser($ben);
        $fromBen = $this->api('POST', '/api/tasks', ['title' => 'Von Ben', 'mode' => 'open', 'assignee' => $clara->getId()]);

        $this->client->loginUser($anna);
        $this->api('DELETE', '/api/admin/members/'.$ben->getId());
        self::assertSame(200, $this->httpStatus());
        $back = $this->find($given['id']);
        self::assertSame([$anna->getId(), 'back'], [$back['assignee'] ?? null, $back['unseen']['k'] ?? null]);
        $kept = $this->find($sub['id']);
        self::assertNotNull($kept);
        self::assertSame([['t' => 'Teil', 'who' => null]], array_map(static fn ($x) => ['t' => $x['t'], 'who' => $x['who']], $kept['items']));
        $this->client->loginUser($clara);
        self::assertSame($clara->getId(), $this->find($fromBen['id'])['owner'] ?? null);
    }

    public function testNotesAndHistory(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $eva = $this->member('eva');
        $this->client->loginUser($anna);
        $t = $this->api('POST', '/api/tasks', ['title' => 'NAS', 'mode' => 'open', 'assignee' => $ben->getId(), 'items' => [['t' => 'Stick'], ['t' => 'Einrichten']]]);
        self::assertSame(['k' => 'new', 'to' => $ben->getId()], ['k' => $t['log'][0]['k'], 'to' => $t['log'][0]['to'] ?? null]);

        // Private Notiz von Anna anhängen, neue Notiz wird mit Ben geteilt
        $priv = $this->api('POST', '/api/notes', ['title' => 'Nur für Anna']);
        $this->api('POST', '/api/tasks/'.$t['id'].'/notes', ['note' => $priv['id']]);
        $r = $this->api('POST', '/api/tasks/'.$t['id'].'/notes', ['title' => 'Zugangsdaten']);
        self::assertSame(['Nur für Anna', 'Zugangsdaten'], array_column($r['notes'], 'title'));
        self::assertSame('note', $r['log'][0]['k']);

        // Ben sieht die geteilte Notiz, die private nur als Platzhalter; in der Notiz steht die Aufgabe
        $this->client->loginUser($ben);
        $x = $this->find($t['id']);
        self::assertSame([false, true], array_column($x['notes'], 'visible'));
        self::assertSame('', $x['notes'][0]['title']);
        $note = $this->api('GET', '/api/notes/'.$x['notes'][1]['id']);
        self::assertSame([['id' => $t['id'], 'title' => 'NAS']], $note['tasks']);

        // Häkchen im Verlauf
        $this->api('POST', '/api/tasks/'.$t['id'].'/check', ['index' => 0]);
        $x = $this->api('POST', '/api/tasks/'.$t['id'].'/check', ['index' => 1]);
        self::assertSame(['done', 'step'], [$x['log'][0]['k'], $x['log'][1]['k']]);
        self::assertSame('Stick', $x['log'][1]['t']);

        // Lösen: Notiz bleibt erhalten
        $x = $this->api('DELETE', '/api/tasks/'.$t['id'].'/notes/'.$x['notes'][1]['id']);
        self::assertCount(1, $x['notes']);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->api('GET', '/api/notes/'.$note['id']);
        self::assertSame(200, $this->httpStatus());

        // Unbeteiligte dürfen nichts anhängen
        $this->client->loginUser($eva);
        $this->api('POST', '/api/tasks/'.$t['id'].'/notes', ['title' => 'X']);
        self::assertSame(404, $this->httpStatus());
    }
}
