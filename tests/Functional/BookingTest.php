<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Calendar\Booking;
use App\Entity\BookingLink;
use App\Entity\Event;
use App\Entity\EventGuest;
use App\Entity\Member;

final class BookingTest extends WorkspaceTestCase
{
    private function link(Member $m, string $kind = 'video', ?\DateTimeImmutable $now = null, int $lead = 0): BookingLink
    {
        $l = new BookingLink($m, 7, $now);
        $l->setTitle('Erstberatung');
        $l->setKind($kind);
        $l->setDuration(30);
        $l->setLead($lead);
        $this->em()->persist($l);
        $this->em()->flush();

        return $l;
    }

    public function testSlotsRespectWorkHoursLeadBuffersAndBusyTimes(): void
    {
        $anna = $this->member('anna');
        $anna->setWorkHours(9 * 60, 12 * 60);
        $mon = new \DateTimeImmutable('2027-01-11 08:00');
        $l = $this->link($anna, now: $mon, lead: 1440);
        $l->setBuffers(15, 15);
        // Dienstag 10–11 belegt, Mittwoch ein als frei markierter Eintrag
        $this->em()->persist(new Event($anna, 'event', 'Kunde', new \DateTimeImmutable('2027-01-12 10:00'), new \DateTimeImmutable('2027-01-12 11:00'), false));
        $free = new Event($anna, 'event', 'Lesen', new \DateTimeImmutable('2027-01-13 09:00'), new \DateTimeImmutable('2027-01-13 12:00'), false);
        $free->setFree(true);
        $this->em()->persist($free);
        $this->em()->flush();

        $slots = static::getContainer()->get(Booking::class)->slots($l, $mon);
        self::assertArrayNotHasKey('2027-01-11', $slots, 'Vorlauf von einem Tag');
        self::assertSame(['09:00', '11:30'], $slots['2027-01-12']);
        self::assertSame(['09:00', '09:30', '10:00', '10:30', '11:00', '11:30'], $slots['2027-01-13']);
        self::assertArrayNotHasKey('2027-01-16', $slots, 'Samstag');
        self::assertSame('2027-01-18', array_key_last($slots), '7 Tage');
    }

    public function testCallbackBookingNeedsPhoneAndWorksOnce(): void
    {
        $anna = $this->member('anna');
        $anna->setWorkdays([0, 1, 2, 3, 4, 5, 6]);
        $anna->setWorkHours(0, 1440);
        $l = $this->link($anna, 'phone');
        $url = '/termin/'.$l->getToken();
        $day = (string) array_key_first(static::getContainer()->get(Booking::class)->slots($l));
        $time = static::getContainer()->get(Booking::class)->slots($l)[$day][0];

        $page = $this->client->request('GET', $url.'?tag='.$day.'&zeit='.$time);
        self::assertResponseIsSuccessful();
        $form = $page->selectButton('Termin buchen')->form();
        $this->client->submit($form, ['name' => 'Lena Weber', 'email' => 'lena@beispiel.example', 'phone' => '']);
        self::assertStringContainsString('Bitte gib eine Telefonnummer an', (string) $this->client->getResponse()->getContent());

        $this->client->submit($form, ['name' => 'Lena Weber', 'email' => 'lena@beispiel.example', 'phone' => '0221 123456', 'message' => 'Bitte nachmittags']);
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Termin gebucht', $html);
        self::assertStringContainsString('Anna ruft dich unter <b>0221 123456</b> an.', $html);

        $this->em()->clear();
        $ev = $this->em()->getRepository(Event::class)->findOneBy([]);
        self::assertNotNull($ev);
        self::assertSame(['Erstberatung · Lena Weber', 'Rückruf: 0221 123456'], [$ev->getTitle(), $ev->getLocation()]);
        self::assertStringContainsString('Bitte nachmittags', $ev->getNote());
        $guest = $this->em()->getRepository(EventGuest::class)->findOneBy(['event' => $ev]);
        self::assertSame(['lena@beispiel.example', 'yes'], [$guest?->getEmail(), $guest?->getStatus()]);

        // Ein Link, ein Termin
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(410);
    }

    public function testHoneypotAndTakenTimesAreRejected(): void
    {
        $anna = $this->member('anna');
        $anna->setWorkdays([0, 1, 2, 3, 4, 5, 6]);
        $anna->setWorkHours(0, 1440);
        $l = $this->link($anna);
        $b = static::getContainer()->get(Booking::class);
        $day = (string) array_key_first($b->slots($l));
        $time = $b->slots($l)[$day][0];
        $form = $this->client->request('GET', '/termin/'.$l->getToken().'?tag='.$day.'&zeit='.$time)->selectButton('Termin buchen')->form();

        $this->client->submit($form, ['name' => 'Bot', 'email' => 'bot@beispiel.example', 'website' => 'http://spam.example']);
        self::assertStringContainsString('Das hat nicht geklappt.', (string) $this->client->getResponse()->getContent());

        // Inzwischen belegt
        $start = new \DateTimeImmutable($day.' '.$time);
        $owner = $this->em()->find(Member::class, $anna->getId());
        self::assertNotNull($owner);
        $this->em()->persist(new Event($owner, 'event', 'Dazwischen', $start, $start->modify('+30 minutes'), false));
        $this->em()->flush();
        $this->client->submit($form, ['name' => 'Lena', 'email' => 'lena@beispiel.example']);
        self::assertStringContainsString('Diese Zeit ist inzwischen vergeben.', (string) $this->client->getResponse()->getContent());
        self::assertCount(1, $this->em()->getRepository(Event::class)->findAll());
    }

    public function testExpiredLinksAreGoneAndCleanedUp(): void
    {
        $anna = $this->member('anna');
        $l = $this->link($anna, now: new \DateTimeImmutable('-9 days'));
        $this->client->request('GET', '/termin/'.$l->getToken());
        self::assertResponseStatusCodeSame(410);
        self::assertSame(1, static::getContainer()->get(Booking::class)->cleanup(new \DateTimeImmutable()));
        self::assertCount(0, $this->em()->getRepository(BookingLink::class)->findAll());
    }

    public function testOwnLinksViaApi(): void
    {
        $anna = $this->member('anna');
        $ben = $this->member('ben');
        $this->client->loginUser($anna);
        $this->api('POST', '/api/booking-links', ['title' => 'Beratung', 'kind' => 'video', 'location' => 'meet.example']);
        self::assertSame(422, $this->httpStatus());
        $l = $this->api('POST', '/api/booking-links', ['title' => 'Beratung', 'kind' => 'place', 'location' => 'Hauptstraße 5, Köln', 'days' => 7, 'duration' => 45, 'bufferBefore' => 10, 'lead' => 120]);
        self::assertSame(['place', 'Hauptstraße 5, Köln', 7, 45, 10, 120], [$l['kind'], $l['location'], $l['days'], $l['duration'], $l['bufferBefore'], $l['lead']]);
        self::assertMatchesRegularExpression('#/termin/[a-f0-9]{24}$#', $l['url']);
        self::assertCount(1, $this->api('GET', '/api/booking-links')['open']);

        $this->client->loginUser($ben);
        self::assertSame([], $this->api('GET', '/api/booking-links')['open']);
        $this->api('DELETE', '/api/booking-links/'.$l['id']);
        self::assertSame(404, $this->httpStatus());

        $this->client->loginUser($anna);
        $this->api('DELETE', '/api/booking-links/'.$l['id']);
        self::assertSame(204, $this->httpStatus());
    }

    public function testGuestCancellationRemovesBookedEvent(): void
    {
        $anna = $this->member('anna');
        $l = $this->link($anna);
        $start = new \DateTimeImmutable('+2 days 10:00');
        $ev = new Event($anna, 'event', 'Erstberatung · Lena', $start, $start->modify('+30 minutes'), false);
        $token = str_repeat('ab', 16);
        $this->em()->persist($ev);
        $this->em()->persist(new EventGuest($ev, 'lena@beispiel.example', 'Lena', $token));
        $l->book($ev, 'Lena', 'lena@beispiel.example', '', '');
        $this->em()->flush();

        $page = $this->client->request('GET', '/antwort/'.$token.'?s=no');
        $this->client->submit($page->selectButton('Termin absagen')->form());
        self::assertStringContainsString('Der Termin ist abgesagt.', (string) $this->client->getResponse()->getContent());
        $this->em()->clear();
        self::assertNotNull($this->em()->find(Event::class, $ev->getId())?->getCancelledAt());
    }
}
