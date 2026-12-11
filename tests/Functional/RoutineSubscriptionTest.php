<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Calendar\Subscriptions;
use App\Entity\Member;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class RoutineSubscriptionTest extends WorkspaceTestCase
{
    private const ICS = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nX-WR-CALNAME:Schulferien NRW\r\n"
        ."BEGIN:VEVENT\r\nUID:a@x\r\nDTSTART;VALUE=DATE:20261221\r\nDTEND;VALUE=DATE:20270107\r\nSUMMARY:Weihnachtsferien\r\nEND:VEVENT\r\n"
        ."BEGIN:VEVENT\r\nUID:b@x\r\nDTSTART;TZID=Europe/Berlin:20261201T180000\r\nDTEND;TZID=Europe/Berlin:20261201T190000\r\nRRULE:FREQ=WEEKLY;COUNT=3\r\nSUMMARY:Elternabend\r\nLOCATION:Aula\r\nEND:VEVENT\r\n"
        ."END:VCALENDAR\r\n";

    public function testParseExpandsSeriesAndAllDay(): void
    {
        $p = static::getContainer()->get(Subscriptions::class)->parse(self::ICS);
        self::assertSame('Schulferien NRW', $p['name']);
        $ferien = array_values(array_filter($p['events'], static fn ($e) => 'Weihnachtsferien' === $e['title']))[0];
        self::assertTrue($ferien['allDay']);
        self::assertSame(['2026-12-21', '2027-01-06'], [$ferien['start']->format('Y-m-d'), $ferien['end']->format('Y-m-d')]);
        $abende = array_values(array_filter($p['events'], static fn ($e) => 'Elternabend' === $e['title']));
        self::assertCount(3, $abende);
        self::assertSame('2026-12-15 18:00', $abende[2]['start']->format('Y-m-d H:i'));
        self::assertSame('Aula', $abende[0]['location']);
    }

    public function testInternalAddressesAreBlocked(): void
    {
        $this->client->loginUser($this->member('anna', Member::ROLE_ADMIN));
        foreach (['http://127.0.0.1/kalender.ics', 'webcal://192.168.1.10/x.ics', 'file:///etc/passwd'] as $url) {
            $r = $this->api('POST', '/api/subscriptions/preview', ['url' => $url]);
            self::assertSame(422, $this->httpStatus(), $url);
            self::assertNotEmpty($r['error']);
        }
    }

    public function testSubscribeShowsEventsOnlyForOwner(): void
    {
        $this->client->disableReboot();
        static::getContainer()->set('http_client', new MockHttpClient(new MockResponse(self::ICS, ['response_headers' => ['ETag' => '"v1"']])));
        $anna = $this->member('anna', Member::ROLE_ADMIN);
        $this->client->loginUser($anna);
        $s = $this->api('POST', '/api/subscriptions', ['url' => 'webcal://93.184.216.34/ferien.ics']);
        self::assertSame('Schulferien NRW', $s['name']);
        self::assertSame('https://93.184.216.34/ferien.ics', $s['url']);
        $cal = $this->api('GET', '/api/calendar?from=2026-11-30&to=2027-01-10');
        $subs = array_values(array_filter($cal['events'], static fn ($e) => 'sub' === $e['kind']));
        self::assertCount(4, $subs);
        self::assertSame('Schulferien NRW', $cal['subscriptions'][0]['name']);
        $this->client->loginUser($this->member('ben'));
        $cal = $this->api('GET', '/api/calendar?from=2026-11-30&to=2027-01-10');
        self::assertSame([], array_values(array_filter($cal['events'], static fn ($e) => 'sub' === $e['kind'])));
    }
}
