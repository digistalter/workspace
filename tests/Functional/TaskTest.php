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

    public function testBlockHoldsSeveralTasksAndSteps(): void
    {
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        $a = $this->api('POST', '/api/tasks', ['title' => 'Angebot', 'items' => [['t' => 'Preise'], ['t' => 'Text'], ['t' => 'Freigabe']]]);
        $b = $this->api('POST', '/api/tasks', ['title' => 'Rückruf Möller']);
        [$s1, $s2, $s3] = array_column($a['items'], 'id');
        $day = (new \DateTimeImmutable('tomorrow'))->format('Y-m-d');
        $ev = $this->api('POST', '/api/events', ['kind' => 'task', 'title' => 'Vormittag', 'start' => $day.'T09:00', 'end' => $day.'T11:00',
            'picks' => [['task' => $a['id'], 'steps' => [$s1, $s2]], ['task' => $b['id']]]]);
        $block = $this->block($ev['id'], $day);
        self::assertSame(['Angebot', 'Rückruf Möller'], array_column($block['picks'], 'title'));
        self::assertCount(3, $block['tasks'], 'Zwei Schritte und eine Aufgabe ohne Schritte');
        self::assertSame([['id' => $ev['id'], 'steps' => [$s1, $s2]]], array_map(static fn ($x) => ['id' => $x['id'], 'steps' => $x['steps']], $this->find($a['id'])['blocks']));

        // Im Block abhaken wirkt auf die Aufgabe; ein Schritt außerhalb des Blocks nicht
        $this->api('POST', '/api/events/'.$ev['id'].'/task', ['task' => $a['id'], 'step' => $s2]);
        $this->api('POST', '/api/events/'.$ev['id'].'/task', ['task' => $a['id'], 'step' => $s3]);
        $this->api('POST', '/api/events/'.$ev['id'].'/task', ['task' => $b['id']]);
        self::assertSame([false, true, false], array_column($this->find($a['id'])['items'], 'done'));
        self::assertTrue($this->find($b['id'])['done']);
        $block = $this->block($ev['id'], $day);
        self::assertSame([false, true, true], array_column($block['tasks'], 'done'), 'Erledigtes bleibt im Block sichtbar');

        // Erledigtes darf bleiben, Neues nur aus dem Backlog; entfernen geht jederzeit
        $this->api('PATCH', '/api/events/'.$ev['id'], ['picks' => [['task' => $b['id']]]]);
        self::assertSame(['Rückruf Möller'], array_column($this->block($ev['id'], $day)['picks'], 'title'));
        $c = $this->api('POST', '/api/tasks', ['title' => 'Schon fertig']);
        $this->api('POST', '/api/tasks/'.$c['id'].'/check', ['index' => 'all']);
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
        $clara = $this->member('clara');
        $this->client->loginUser($anna);
        $t = $this->api('POST', '/api/tasks', ['title' => 'Messe', 'assignee' => $ben->getId(), 'items' => [['t' => 'Stand'], ['t' => 'Flyer', 'who' => $clara->getId()]]]);
        self::assertFalse($t['accepted']);
        self::assertSame([true, false], array_column($t['items'], 'ok'));
        $flyer = $t['items'][1]['id'];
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
        self::assertSame(['Stand'], array_column($this->block($ev['id'], $day)['picks'][0]['steps'], 't'), 'Nur Bens eigene Schritte');

        // Clara lehnt ihren Schritt ab: er geht an Ben, die Begründung steht im Verlauf
        $this->client->loginUser($clara);
        $r = $this->api('POST', $url.'/decline', ['step' => $flyer, 'reason' => 'Keine Zeit diese Woche']);
        self::assertTrue($r['gone']);
        $this->client->loginUser($ben);
        $t = $this->find($t['id']);
        self::assertSame([null, null], array_column($t['items'], 'who'));
        self::assertSame(['decline', 'Flyer', 'Keine Zeit diese Woche'], [$t['log'][0]['k'], $t['log'][0]['t'], $t['log'][0]['r']]);
        self::assertSame('declined', $t['unseen']['k']);

        // Ben lehnt die ganze Aufgabe ab: zurück an Anna, aus seinem Block verschwunden
        $this->api('POST', $url.'/decline', ['reason' => 'Bin im Urlaub']);
        $this->client->loginUser($anna);
        $t = $this->find($t['id']);
        self::assertSame([$anna->getId(), true], [$t['assignee'], $t['accepted']]);
        self::assertSame('Bin im Urlaub', $t['log'][0]['r']);
        $this->client->loginUser($ben);
        self::assertSame([], $this->block($ev['id'], $day)['picks']);
    }

    /** @return array<string, mixed> */
    private function block(int $id, string $day): array
    {
        $cal = $this->api('GET', '/api/calendar?from='.$day.'&to='.(new \DateTimeImmutable($day.' +1 day'))->format('Y-m-d'));

        return array_values(array_filter($cal['events'], static fn ($e) => $e['id'] === $id))[0];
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
                self::assertSame('Konzentriert arbeiten', $block['title']);
        // Aufgaben entstehen nicht aus Arbeitsblöcken
        self::assertSame([], $block['picks']);
        self::assertSame([], array_values(array_filter($this->api('GET', '/api/tasks'), static fn ($t) => 'Konzentriert arbeiten' === $t['title'])));
    }

    public function testTemplatesBecomeTasks(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->client->loginUser($anna);
        $t = $this->api('POST', '/api/tasks', ['title' => 'Monatsabschluss', 'note' => 'Wie immer', 'items' => [['t' => 'Belege'], ['t' => 'Bank']]]);
        $tpl = $this->api('POST', '/api/templates', ['fromTask' => $t['id']]);
        self::assertSame(['Monatsabschluss', 'Wie immer', ['Belege', 'Bank']], [$tpl['title'], $tpl['note'], $tpl['items']]);
        $this->api('PATCH', '/api/templates/'.$tpl['id'], ['items' => ['Belege', '', 'Bank', 'Steuer']]);
        $due = (new \DateTimeImmutable('+10 days'))->format('Y-m-d');
        $n = $this->api('POST', '/api/templates/'.$tpl['id'].'/use', ['due' => $due]);
        self::assertSame(['Monatsabschluss', 'due', $due, ['Belege', 'Bank', 'Steuer'], true], [$n['title'], $n['mode'], $n['due'], array_column($n['items'], 't'), $n['accepted']]);

        // Vorlagen sind persönlich
        $this->client->loginUser($this->member('ben'));
        self::assertSame([], $this->api('GET', '/api/templates'));
        $this->api('POST', '/api/templates/'.$tpl['id'].'/use');
        self::assertSame(404, $this->httpStatus());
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
