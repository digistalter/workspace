<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Calendar\Booking;
use App\Calendar\GuestInvites;
use App\Entity\BookingLink;
use App\Entity\EventGuest;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** Eigene Terminlinks anlegen, auflisten und löschen */
#[Route('/api/booking-links')]
final class BookingLinkController extends ApiBase
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly GuestInvites $invites, private readonly Booking $booking) {}

    #[Route('', methods: ['GET'])]
    public function list(Request $r): JsonResponse
    {
        $me = $this->me();
        $now = new \DateTimeImmutable();
        $links = [];
        $booked = [];
        foreach ($this->em->getRepository(BookingLink::class)->findBy(['owner' => $me], ['createdAt' => 'DESC']) as $l) {
            $upcoming = $this->booking->bookings($l, $now);
            $links[] = $this->linkJson($l, $r) + ['upcoming' => \count($upcoming)];
            foreach ($upcoming as $e) {
                $booked[] = ['id' => $e->getId(), 'linkId' => $l->getId(), 'title' => $l->getTitle(), 'kinds' => $l->getKinds(),
                    'guest' => $this->em->getRepository(EventGuest::class)->findOneBy(['event' => $e])?->getName() ?? '', 'start' => $e->getStartsAt()->format('Y-m-d\\TH:i')];
            }
        }
        usort($booked, static fn (array $a, array $b) => strcmp($a['start'], $b['start']));

        return new JsonResponse(['links' => $links, 'booked' => $booked, 'mailbox' => [] !== $this->invites->accounts($me)]);
    }

    #[Route('', methods: ['POST'])]
    public function create(Request $r): JsonResponse
    {
        $b = $this->body($r);
        $kinds = array_values(array_intersect(BookingLink::KINDS, array_map('strval', (array) ($b['kinds'] ?? []))));
        if ([] === $kinds) {
            return $this->fail('Bitte wähle mindestens eine Art.');
        }
        $video = \in_array('video', $kinds, true) ? trim((string) ($b['videoUrl'] ?? '')) : '';
        $address = \in_array('place', $kinds, true) ? trim((string) ($b['address'] ?? '')) : '';
        if ('' !== $video && !preg_match('#^https?://\S+$#i', $video)) {
            return $this->fail('Der Videolink muss mit https:// beginnen.');
        }
        if (\in_array('place', $kinds, true) && '' === $address) {
            return $this->fail('Bitte gib die Adresse für Termine vor Ort an.');
        }
        $l = new BookingLink($this->me(), (int) ($b['days'] ?? 14));
        $l->setTitle((string) ($b['title'] ?? ''));
        $l->setKinds($kinds);
        $l->setVideoUrl($video);
        $l->setAddress($address);
        $l->setDuration((int) ($b['duration'] ?? 30));
        $l->setBuffers((int) ($b['bufferBefore'] ?? 0), (int) ($b['bufferAfter'] ?? 0));
        $l->setLead((int) ($b['lead'] ?? 1440));
        $l->setMaxPerDay((int) ($b['maxPerDay'] ?? 0));
        $this->em->persist($l);
        $this->em->flush();

        return new JsonResponse($this->linkJson($l, $r) + ['upcoming' => 0], 201);
    }

    /** Löschen: gebuchte Termine bleiben im Kalender */
    #[Route('/{id}', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(int $id): JsonResponse
    {
        $l = $this->em->getRepository(BookingLink::class)->findOneBy(['id' => $id, 'owner' => $this->me()]) ?? throw $this->createNotFoundException();
        $this->em->remove($l);
        $this->em->flush();

        return new JsonResponse(null, 204);
    }

    /** @return array<string, mixed> */
    private function linkJson(BookingLink $l, Request $r): array
    {
        return [
            'id' => $l->getId(), 'title' => $l->getTitle(), 'kinds' => $l->getKinds(), 'videoUrl' => $l->getVideoUrl(), 'address' => $l->getAddress(),
            'days' => $l->getDays(), 'duration' => $l->getDuration(), 'bufferBefore' => $l->getBufferBefore(), 'bufferAfter' => $l->getBufferAfter(), 'lead' => $l->getLead(),
            'maxPerDay' => $l->getMaxPerDay(), 'url' => $r->getSchemeAndHttpHost().'/termin/'.$l->getToken(),
        ];
    }
}
