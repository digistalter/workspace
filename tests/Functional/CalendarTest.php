<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Member;

final class CalendarTest extends WorkspaceTestCase
{
    private function week(): array
    {
        $mon = new \DateTimeImmutable('monday next week');

        return [$mon, $mon->modify('+7 days')];
    }

    public function testPhoneAgendaMayLoadAFullYear(): void
    {
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        $this->api('GET', '/api/calendar?from=2026-12-07&to=2028-01-03');
        self::assertSame(200, $this->httpStatus());
        $this->api('GET', '/api/calendar?from=2026-12-07&to=2028-02-07');
        self::assertSame(422, $this->httpStatus());
        $this->api('GET', '/api/calendar?from=2026-12-07&to=2026-12-07');
        self::assertSame(422, $this->httpStatus());
    }

    public function testOthersSeeBusyForPrivateEntries(): void
    {
        [$mon] = $this->week();
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->client->loginUser($anna);
        $this->api('POST', '/api/events', ['kind' => 'event', 'title' => 'Zahnarzt', 'start' => $mon->format('Y-m-d').'T10:00', 'end' => $mon->format('Y-m-d').'T11:00', 'private' => true]);
        $this->api('POST', '/api/events', ['kind' => 'task', 'title' => 'Angebot schreiben', 'start' => $mon->format('Y-m-d').'T13:00', 'end' => $mon->format('Y-m-d').'T15:00', 'tasks' => ['Preise', 'Text']]);
        self::assertSame(200, $this->httpStatus());

        $this->client->loginUser($ben);
        $r = $this->api('GET', '/api/calendar?from='.$mon->format('Y-m-d').'&to='.$mon->modify('+7 days')->format('Y-m-d'));
        $titles = array_column($r['events'], 'title');
        self::assertContains('Belegt', $titles);
        self::assertContains('Angebot schreiben', $titles);
        self::assertNotContains('Zahnarzt', $titles);
        $busy = array_values(array_filter($r['events'], static fn ($e) => 'Belegt' === $e['title']))[0];
        self::assertSame('busy', $busy['kind']);
        self::assertArrayNotHasKey('location', $busy);
    }

    public function testEventsShownAsFree(): void
    {
        [$mon] = $this->week();
        $d = $mon->format('Y-m-d');
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->client->loginUser($anna);
        $this->api('POST', '/api/events', ['kind' => 'event', 'title' => 'Handwerker', 'start' => $d.'T09:00', 'end' => $d.'T12:00', 'free' => true]);
        $this->api('POST', '/api/events', ['kind' => 'event', 'title' => 'Paket', 'start' => $d.'T14:00', 'end' => $d.'T16:00', 'free' => true, 'private' => true]);
        $this->api('POST', '/api/events', ['kind' => 'task', 'title' => 'Aufgabe', 'start' => $d.'T17:00', 'end' => $d.'T18:00', 'free' => true]);
        $mine = $this->api('GET', '/api/calendar?from='.$d.'&to='.$mon->modify('+1 day')->format('Y-m-d'))['events'];
        $by = static fn (array $list, string $start) => array_values(array_filter($list, static fn ($e) => $e['start'] === $start))[0];
        self::assertTrue($by($mine, $d.'T09:00')['free']);
        self::assertFalse($by($mine, $d.'T17:00')['free'], 'Nur Termine können frei sein');

        // Für andere: blass mit Titel; privat nur der Rahmen ohne Titel
        $this->client->loginUser($ben);
        $theirs = $this->api('GET', '/api/calendar?from='.$d.'&to='.$mon->modify('+1 day')->format('Y-m-d'))['events'];
        self::assertSame('Handwerker', $by($theirs, $d.'T09:00')['title']);
        self::assertTrue($by($theirs, $d.'T09:00')['free']);
        self::assertSame('', $by($theirs, $d.'T14:00')['title']);
        self::assertSame('busy', $by($theirs, $d.'T14:00')['kind']);
        self::assertTrue($by($theirs, $d.'T14:00')['free']);
    }

    public function testSharedEventRules(): void
    {
        [$mon] = $this->week();
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $ben->setShowDetails(false);
        $this->em()->flush();
        $this->client->loginUser($anna);
        $id = $this->api('POST', '/api/events', ['kind' => 'event', 'title' => 'Teamfoto', 'start' => $mon->format('Y-m-d').'T14:00', 'end' => $mon->format('Y-m-d').'T15:00', 'with' => [$ben->getId()]])['id'];

        $this->client->loginUser($ben);
        $q = '/api/calendar?from='.$mon->format('Y-m-d').'&to='.$mon->modify('+7 days')->format('Y-m-d');
        $this->api('POST', "/api/events/$id/rsvp", ['status' => 'yes']);
        $e = $this->api('GET', $q)['events'][0];
        self::assertSame('Teamfoto', $e['title']);
        self::assertSame('yes', $e['myStatus']);
        // Ben darf den Termin nicht ändern
        $this->api('PATCH', "/api/events/$id", ['title' => 'Anders']);
        self::assertSame(404, $this->httpStatus());

        // Anna verschiebt: Zusage zurück auf offen, Punkt bis zum Öffnen
        $this->client->loginUser($anna);
        $this->api('PATCH', "/api/events/$id", ['start' => $mon->format('Y-m-d').'T16:00', 'end' => $mon->format('Y-m-d').'T17:00']);
        $this->client->loginUser($ben);
        $e = $this->api('GET', $q)['events'][0];
        self::assertSame('open', $e['myStatus']);
        self::assertTrue($e['unseen']);
        self::assertSame('neue Uhrzeit', $e['changeNote']);

        // Anna sagt ab: für Ben bleibt er durchgestrichen stehen, bis er ihn wegräumt
        $this->client->loginUser($anna);
        $this->api('DELETE', "/api/events/$id");
        self::assertSame([], $this->api('GET', $q)['events']);
        $this->client->loginUser($ben);
        $e = $this->api('GET', $q)['events'][0];
        self::assertTrue($e['cancelled']);
        $this->api('POST', "/api/events/$id/dismiss");
        self::assertSame([], $this->api('GET', $q)['events']);
    }

    public function testVacationIsCountedAndFrozen(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->client->loginUser($anna);
        $this->api('PUT', '/api/settings/calendar', ['vacationDays' => 30]);
        $c = $this->api('GET', '/api/vacation/count?from=2026-12-21&to=2027-01-08');
        self::assertSame([2026 => 8, 2027 => 5], array_map('intval', $c['perYear']));
        $id = $this->api('POST', '/api/events', ['kind' => 'vac', 'start' => '2026-12-21', 'end' => '2027-01-08', 'allDay' => true])['id'];
        // Arbeitstage ändern sich später: der eingetragene Urlaub bleibt bei seiner Zahl
        $this->api('PUT', '/api/settings/calendar', ['workdays' => [0, 1, 2]]);
        $r = $this->api('GET', '/api/calendar?from=2026-12-21&to=2027-01-04');
        $v = array_values(array_filter($r['events'], static fn ($e) => $e['id'] === $id))[0];
        self::assertEquals([2026 => 8, 2027 => 5], $v['vacationDays']);
        self::assertSame(30.0, (float) $r['vacation']['total'], 'Kein Resturlaub aus dem Vorjahr');
        $s = $this->api('GET', '/api/settings/calendar');
        self::assertSame([8.0, 0.0], [(float) $s['vacYear'], (float) $s['vacLast']]);
    }

    public function testHomeofficeBar(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $ben->setWorkdays([0, 1, 2, 3, 5]);
        $this->em()->flush();
        $this->client->loginUser($anna);
        $tue = new \DateTimeImmutable('tuesday next week');
        $this->api('POST', '/api/workplace', ['date' => $tue->format('Y-m-d'), 'place' => 'home']);
        self::assertSame(200, $this->httpStatus());
        $fri = $tue->modify('+3 days');
        $r = $this->api('GET', '/api/calendar?from='.$tue->modify('-1 day')->format('Y-m-d').'&to='.$tue->modify('+6 days')->format('Y-m-d'));
        self::assertSame([['id' => $anna->getId(), 'state' => 'home']], $r['presence'][$tue->format('Y-m-d')]['people']);
        // Ben hat freitags frei; an Tagen, an denen die meisten arbeiten, steht er als „frei“ da
        self::assertSame([['id' => $ben->getId(), 'state' => 'off']], $r['presence'][$fri->format('Y-m-d')]['people']);
        // Sonntag arbeitet niemand: niemand steht als frei da
        self::assertSame([], $r['presence'][$tue->modify('+5 days')->format('Y-m-d')]['people']);
        // Tage vor Beginn der Geschichte lassen sich nicht ändern
        $this->api('POST', '/api/workplace', ['date' => (new \DateTimeImmutable('-3 days'))->format('Y-m-d'), 'place' => 'home']);
        self::assertSame(422, $this->httpStatus());
    }

    public function testMovingOneOccurrenceKeepsInvitees(): void
    {
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $ben = $this->member('ben');
        $this->client->loginUser($anna);
        $mon = new \DateTimeImmutable('monday next week');
        $id = $this->api('POST', '/api/events', ['kind' => 'event', 'title' => 'Runde', 'start' => $mon->format('Y-m-d').'T10:00', 'end' => $mon->format('Y-m-d').'T11:00', 'repeat' => 'weekly', 'with' => [$ben->getId()]])['id'];
        $occ = $mon->modify('+7 days')->format('Y-m-d');
        $this->api('PATCH', '/api/events/'.$id, ['scope' => 'one', 'occ' => $occ, 'start' => $occ.'T14:00', 'end' => $occ.'T15:00']);
        $this->client->loginUser($ben);
        $r = $this->api('GET', '/api/calendar?from='.$mon->format('Y-m-d').'&to='.$mon->modify('+14 days')->format('Y-m-d'));
        $moved = array_values(array_filter($r['events'], static fn ($e) => $e['start'] === $occ.'T14:00'))[0];
        self::assertSame([['id' => $ben->getId(), 'status' => 'open']], $moved['with']);
        self::assertSame('neue Uhrzeit', $moved['changeNote']);
        self::assertTrue($moved['unseen']);
        $this->client->loginUser($anna);
        // Nur den Titel eines Vorkommens ändern: Tag und Zeit bleiben
        $occ2 = $mon->modify('+14 days')->format('Y-m-d');
        $this->api('PATCH', '/api/events/'.$id, ['scope' => 'one', 'occ' => $occ2, 'title' => 'Runde (verkürzt)']);
        $r = $this->api('GET', '/api/calendar?from='.$occ2.'&to='.$mon->modify('+15 days')->format('Y-m-d'));
        self::assertSame($occ2.'T10:00', array_values(array_filter($r['events'], static fn ($e) => 'Runde (verkürzt)' === $e['title']))[0]['start']);
    }
}
