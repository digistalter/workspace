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
        $this->client->loginUser($anna);
        $due = (new \DateTimeImmutable('+3 days'))->format('Y-m-d');
        $t = $this->api('POST', '/api/tasks', ['title' => 'Messestand', 'mode' => 'due', 'due' => $due, 'assignee' => $ben->getId()]);
        self::assertSame(200, $this->httpStatus());
        self::assertSame([$anna->getId(), $ben->getId(), $due], [$t['owner'], $t['assignee'], $t['due']]);
        self::assertArrayNotHasKey('items', $t);
        self::assertNull($t['unseen'], 'für die Vergebende nicht neu');

        // Ben: neu für ihn, steht in seinem Kalender als Fälligkeit
        $this->client->loginUser($ben);
        self::assertSame(['k' => 'new', 'by' => $anna->getId()], $this->find($t['id'])['unseen'] ?? null);
        $this->api('POST', '/api/tasks/'.$t['id'].'/seen');
        self::assertNull($this->find($t['id'])['unseen']);
        $cal = $this->api('GET', '/api/calendar?from='.(new \DateTimeImmutable('today'))->format('Y-m-d').'&to='.(new \DateTimeImmutable('+7 days'))->format('Y-m-d'));
        self::assertSame([[$t['id'], $due]], array_map(static fn ($d) => [$d['id'], $d['date']], $cal['todo']['due']));

        // Clara ist nicht beteiligt
        $this->client->loginUser($this->member('clara'));
        self::assertNull($this->find($t['id']));
        $this->api('POST', '/api/tasks/'.$t['id'].'/check');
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

    public function testBlockHoldsSeveralTasks(): void
    {
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        $a = $this->api('POST', '/api/tasks', ['title' => 'Angebot']);
        $b = $this->api('POST', '/api/tasks', ['title' => 'Rückruf Möller']);
        $day = (new \DateTimeImmutable('tomorrow'))->format('Y-m-d');
        $ev = $this->api('POST', '/api/events', ['kind' => 'task', 'title' => 'Vormittag', 'start' => $day.'T09:00', 'end' => $day.'T11:00',
            'picks' => [['task' => $a['id']], ['task' => $b['id']]]]);
        $block = $this->block($ev['id'], $day);
        self::assertSame(['Angebot', 'Rückruf Möller'], array_column($block['picks'], 'title'));
        self::assertCount(2, $block['tasks']);
        self::assertSame([$ev['id']], array_column($this->find($a['id'])['blocks'], 'id'));

        // Im Block abhaken wirkt auf die Aufgabe
        $this->api('POST', '/api/events/'.$ev['id'].'/task', ['task' => $b['id']]);
        self::assertTrue($this->find($b['id'])['done']);
        self::assertFalse($this->find($a['id'])['done']);
        self::assertSame([false, true], array_column($this->block($ev['id'], $day)['tasks'], 'done'), 'Erledigtes bleibt im Block sichtbar');

        // Erledigtes darf bleiben, Neues nur aus dem Backlog; entfernen geht jederzeit
        $this->api('PATCH', '/api/events/'.$ev['id'], ['picks' => [['task' => $b['id']]]]);
        self::assertSame(['Rückruf Möller'], array_column($this->block($ev['id'], $day)['picks'], 'title'));
        $c = $this->api('POST', '/api/tasks', ['title' => 'Schon fertig']);
        $this->api('POST', '/api/tasks/'.$c['id'].'/check');
        $this->api('PATCH', '/api/events/'.$ev['id'], ['picks' => [['task' => $b['id']], ['task' => $c['id']]]]);
        self::assertSame(['Rückruf Möller'], array_column($this->block($ev['id'], $day)['picks'], 'title'));

        // Löschen der Aufgabe lässt den Block stehen
        $this->api('DELETE', '/api/tasks/'.$b['id']);
        self::assertSame([], $this->block($ev['id'], $day)['picks']);
    }

    public function testSeriesChoosesPerDate(): void
    {
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        $a = $this->api('POST', '/api/tasks', ['title' => 'Buchhaltung']);
        $b = $this->api('POST', '/api/tasks', ['title' => 'Ablage']);
        $mon = new \DateTimeImmutable('monday next week');
        $d1 = $mon->format('Y-m-d');
        $d2 = $mon->modify('+7 days')->format('Y-m-d');
        $ev = $this->api('POST', '/api/events', ['kind' => 'task', 'title' => 'Büro', 'start' => $d1.'T08:00', 'end' => $d1.'T09:00', 'repeat' => 'weekly', 'picks' => [['task' => $a['id']]]]);
        $this->api('PATCH', '/api/events/'.$ev['id'], ['occ' => $d2, 'picks' => [['task' => $b['id']]]]);
        self::assertSame(['Buchhaltung'], array_column($this->block($ev['id'], $d1)['picks'], 'title'));
        self::assertSame(['Ablage'], array_column($this->block($ev['id'], $d2)['picks'], 'title'));
    }

    public function testAssignmentIsAcceptedOrDeclined(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->client->loginUser($anna);
        $t = $this->api('POST', '/api/tasks', ['title' => 'Messe', 'assignee' => $ben->getId()]);
        self::assertFalse($t['accepted']);
        $url = '/api/tasks/'.$t['id'];

        // Vor der Annahme steht nichts im Backlog: Ben kann sie nicht in einen Block nehmen
        $this->client->loginUser($ben);
        $day = (new \DateTimeImmutable('tomorrow'))->format('Y-m-d');
        $ev = $this->api('POST', '/api/events', ['kind' => 'task', 'start' => $day.'T09:00', 'end' => $day.'T10:00', 'picks' => [['task' => $t['id']]]]);
        self::assertSame([], $this->block($ev['id'], $day)['picks']);
        $this->api('POST', $url.'/decline', ['reason' => '']);
        self::assertSame(422, $this->httpStatus());
        self::assertTrue($this->api('POST', $url.'/accept')['accepted']);
        $this->api('PATCH', '/api/events/'.$ev['id'], ['picks' => [['task' => $t['id']]]]);
        self::assertSame(['Messe'], array_column($this->block($ev['id'], $day)['picks'], 'title'));

        // Ben lehnt ab: zurück an Anna, aus seinem Block verschwunden
        $r = $this->api('POST', $url.'/decline', ['reason' => 'Bin im Urlaub']);
        self::assertTrue($r['gone']);
        $this->client->loginUser($anna);
        $t = $this->find($t['id']);
        self::assertSame([$anna->getId(), true], [$t['assignee'], $t['accepted']]);
        self::assertSame(['decline', 'Bin im Urlaub'], [$t['log'][0]['k'], $t['log'][0]['r']]);
        self::assertSame('declined', $t['unseen']['k']);
        $this->client->loginUser($ben);
        self::assertSame([], $this->block($ev['id'], $day)['picks']);
    }

    /** @return array<string, mixed> */
    private function block(int $id, string $day): array
    {
        $cal = $this->api('GET', '/api/calendar?from='.$day.'&to='.(new \DateTimeImmutable($day.' +1 day'))->format('Y-m-d'));

        return array_values(array_filter($cal['events'], static fn ($e) => $e['id'] === $id))[0];
    }

    public function testEffort(): void
    {
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        $t = $this->api('POST', '/api/tasks', ['title' => 'Angebot']);
        self::assertNull($t['spent']);
        self::assertSame(90, $this->api('PATCH', '/api/tasks/'.$t['id'], ['spent' => 90])['spent']);
        self::assertNull($this->api('PATCH', '/api/tasks/'.$t['id'], ['spent' => null])['spent']);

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
                self::assertSame('Konzentriert arbeiten', $block['title']);
        // Aufgaben entstehen nicht aus Arbeitsblöcken
        self::assertSame([], $block['picks']);
        self::assertSame([], array_values(array_filter($this->api('GET', '/api/tasks'), static fn ($t) => 'Konzentriert arbeiten' === $t['title'])));
    }

    public function testTemplatesAreGone(): void
    {
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        $this->api('GET', '/api/templates');
        self::assertSame(404, $this->httpStatus());
    }

    public function testRightsAndNotices(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $clara = $this->member('clara');
        $this->client->loginUser($anna);
        $due = (new \DateTimeImmutable('+5 days'))->format('Y-m-d');
        $t = $this->api('POST', '/api/tasks', ['title' => 'Flyer', 'mode' => 'due', 'due' => $due, 'assignee' => $ben->getId()]);
        $url = '/api/tasks/'.$t['id'];

        // Ben darf Beschreibung ändern, aber nicht Titel, Termin oder Zuteilung
        $this->client->loginUser($ben);
        $this->api('POST', $url.'/accept');
        $r = $this->api('PATCH', $url, ['title' => 'Anders', 'mode' => 'due', 'due' => '2030-01-01', 'assignee' => $clara->getId(), 'note' => 'Papier bestellt']);
        self::assertSame(['Flyer', $due, $ben->getId(), 'Papier bestellt'], [$r['title'], $r['due'], $r['assignee'], $r['note']]);
        self::assertFalse($r['canSchedule']);

        // Ben erledigt sie: Anna bekommt einen Hinweis
        self::assertTrue($this->api('POST', $url.'/check', ['done' => true])['done']);
        $this->client->loginUser($anna);
        $news = array_values(array_filter($this->api('GET', '/api/tasks/news'), static fn ($n) => $n['id'] === $t['id']));
        self::assertSame([['done', 'Ben']], array_map(static fn ($n) => [$n['k'], $n['byName']], $news));
        $this->api('POST', $url.'/seen');
        self::assertSame([], array_values(array_filter($this->api('GET', '/api/tasks/news'), static fn ($n) => $n['id'] === $t['id'])));
        self::assertFalse($this->api('POST', $url.'/check')['done'], 'Anna öffnet sie wieder');
    }

    public function testRemovingAPersonKeepsTheirTasks(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $clara = $this->member('clara');
        $this->client->loginUser($anna);
        $given = $this->api('POST', '/api/tasks', ['title' => 'Für Ben', 'mode' => 'open', 'assignee' => $ben->getId()]);
        $this->client->loginUser($ben);
        $fromBen = $this->api('POST', '/api/tasks', ['title' => 'Von Ben', 'mode' => 'open', 'assignee' => $clara->getId()]);

        $this->client->loginUser($anna);
        $this->api('DELETE', '/api/admin/members/'.$ben->getId());
        self::assertSame(200, $this->httpStatus());
        $back = $this->find($given['id']);
        self::assertSame([$anna->getId(), 'back'], [$back['assignee'] ?? null, $back['unseen']['k'] ?? null]);
        $this->client->loginUser($clara);
        self::assertSame($clara->getId(), $this->find($fromBen['id'])['owner'] ?? null);
    }

    public function testNotesAndHistory(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $eva = $this->member('eva');
        $this->client->loginUser($anna);
        $t = $this->api('POST', '/api/tasks', ['title' => 'NAS', 'mode' => 'open', 'assignee' => $ben->getId()]);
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
        $this->api('POST', '/api/tasks/'.$t['id'].'/check');
        $x = $this->api('POST', '/api/tasks/'.$t['id'].'/check');
        self::assertSame(['reopen', 'done'], [$x['log'][0]['k'], $x['log'][1]['k']]);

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
