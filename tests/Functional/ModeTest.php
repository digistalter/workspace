<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Calendar\PresenceHistory;
use App\Entity\Member;
use App\Entity\Workplace;
use App\Entity\WorkspaceSettings;

final class ModeTest extends WorkspaceTestCase
{
    private function single(): Member
    {
        $ws = $this->em()->find(WorkspaceSettings::class, 1);
        $ws->chooseMode(WorkspaceSettings::MODE_SINGLE);
        $this->em()->flush();
        $me = $this->member('alex', Member::ROLE_ADMIN);
        $this->client->loginUser($me);

        return $me;
    }

    public function testSingleHasNoTeamFunctions(): void
    {
        $me = $this->single();
        $w = $this->api('GET', '/api/admin/workspace');
        self::assertTrue($w['single']);
        self::assertSame(1, $w['maxPeople']);

        $this->api('POST', '/api/admin/invitations', ['name' => 'Ben']);
        self::assertSame(409, $this->httpStatus());
        $this->api('POST', '/api/admin/shared', ['name' => 'Info', 'address' => 'info@beispiel.example', 'password' => 'x']);
        self::assertSame(409, $this->httpStatus());

        $note = $this->api('POST', '/api/notes', ['title' => 'Idee']);
        $this->api('PUT', '/api/notes/'.$note['id'].'/share', ['all' => true]);
        self::assertSame(409, $this->httpStatus());

        // Kontakte sind immer privat
        $c = $this->api('POST', '/api/contacts', ['address' => 'lena@beispiel.example', 'name' => 'Lena', 'shared' => true]);
        self::assertFalse($c['shared']);
        $c = $this->api('PATCH', '/api/contacts/'.$c['id'], ['shared' => true]);
        self::assertFalse($c['shared']);

        // Die App weiß Bescheid
        $this->client->request('GET', '/kalender');
        self::assertStringContainsString('"single":true', (string) $this->client->getResponse()->getContent());
        self::assertSame($me->getId(), $this->api('GET', '/api/people')[0]['id'] ?? $me->getId());
    }

    public function testSingleBecomesTeamOnceAndForAll(): void
    {
        $this->single();
        $w = $this->api('POST', '/api/admin/team');
        self::assertSame(200, $this->httpStatus());
        self::assertFalse($w['single']);
        self::assertSame(Member::MAX_PEOPLE, $w['maxPeople']);
        $r = $this->api('POST', '/api/admin/invitations', ['name' => 'Ben']);
        self::assertSame(200, $this->httpStatus());
        self::assertStringContainsString('/einladung/', $r['link']);
        // Ein zweites Mal ändert nichts, zurück gibt es nicht
        self::assertFalse($this->api('POST', '/api/admin/team')['single']);
        self::assertFalse($this->em()->find(WorkspaceSettings::class, 1)->isSingle());
    }

    public function testExistingWorkspacesStayTeam(): void
    {
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        self::assertFalse($this->api('GET', '/api/admin/workspace')['single']);
        $this->api('POST', '/api/admin/invitations', ['name' => 'Ben']);
        self::assertSame(200, $this->httpStatus());
    }

    public function testPastHomeofficeStaysWhenFixedDaysChange(): void
    {
        $me = $this->single();
        $em = $this->em();
        // Geschichte beginnt vor zwei Wochen; Montag bis Freitag Arbeit, mittwochs Homeoffice
        $ws = $em->find(WorkspaceSettings::class, 1);
        $start = new \DateTimeImmutable('monday -2 weeks');
        $r = new \ReflectionProperty(WorkspaceSettings::class, 'presenceSince');
        $r->setValue($ws, $start);
        $ws->setPresenceFixed($start->modify('-1 day'));
        $cr = new \ReflectionProperty(Member::class, 'createdAt');
        $cr->setValue($me, $start->modify('-30 days'));
        $me->setHomeofficeDays([2]);
        $em->flush();

        // Homeoffice-Tage ändern: vorher wird die Vergangenheit festgeschrieben
        $this->api('PUT', '/api/settings/calendar', ['homeofficeDays' => [4]]);
        self::assertSame(200, $this->httpStatus());
        $wed = $start->modify('+2 days');
        $row = $em->getRepository(Workplace::class)->findOneBy(['member' => $me, 'day' => $wed]);
        self::assertSame('home', $row?->getPlace());

        $cal = $this->api('GET', '/api/calendar?from='.$start->format('Y-m-d').'&to='.$start->modify('+7 days')->format('Y-m-d'));
        self::assertSame([['id' => $me->getId(), 'state' => 'home']], $cal['presence'][$wed->format('Y-m-d')]['people']);
        self::assertSame([], $cal['presence'][$start->modify('+4 days')->format('Y-m-d')]['people'], 'Freitag war damals Büro (oder Feiertag)');
        self::assertTrue($cal['presence'][$start->format('Y-m-d')]['canHome'], 'Vergangene Tage lassen sich nachtragen');

        // Nachtragen: Montag vor zwei Wochen war doch Homeoffice
        $this->api('POST', '/api/workplace', ['date' => $start->format('Y-m-d'), 'place' => 'home']);
        self::assertSame(200, $this->httpStatus());
        $cal = $this->api('GET', '/api/calendar?from='.$start->format('Y-m-d').'&to='.$start->modify('+7 days')->format('Y-m-d'));
        self::assertSame([['id' => $me->getId(), 'state' => 'home']], $cal['presence'][$start->format('Y-m-d')]['people']);

        // Zähler im laufenden Jahr (nur Tage, die in diesem Jahr liegen)
        $expect = \count(array_filter([$start, $wed, $wed->modify('+7 days')], static fn ($d) => $d->format('Y') === date('Y')));
        $s = $this->api('GET', '/api/settings/calendar');
        self::assertGreaterThanOrEqual($expect, $s['homeYear']);

        // Vor dem Beginn der Geschichte geht nichts
        $this->api('POST', '/api/workplace', ['date' => $start->modify('-1 day')->format('Y-m-d'), 'place' => 'home']);
        self::assertSame(422, $this->httpStatus());
    }

    public function testCronFixesPastDaysOnce(): void
    {
        $me = $this->single();
        $em = $this->em();
        $ws = $em->find(WorkspaceSettings::class, 1);
        $start = new \DateTimeImmutable('monday -1 week');
        (new \ReflectionProperty(WorkspaceSettings::class, 'presenceSince'))->setValue($ws, $start);
        $ws->setPresenceFixed($start->modify('-1 day'));
        (new \ReflectionProperty(Member::class, 'createdAt'))->setValue($me, $start->modify('-30 days'));
        $em->flush();
        /** @var PresenceHistory $h */
        $h = static::getContainer()->get(PresenceHistory::class);
        $n = $h->fixPast($start->modify('+7 days'));
        $workdays = \count(array_filter(array_map(static fn ($i) => $start->modify("+$i days"), range(0, 4)), static fn ($d) => !\App\Calendar\Holidays::isHoliday($d, '')));
        self::assertSame($workdays, $n, 'Montag bis Freitag ohne Feiertage');
        self::assertSame(0, $h->fixPast($start->modify('+7 days')));
    }
}
