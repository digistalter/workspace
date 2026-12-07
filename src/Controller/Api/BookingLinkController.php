<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Calendar\GuestInvites;
use App\Entity\BookingLink;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** Eigene Terminlinks anlegen, auflisten und löschen */
#[Route('/api/booking-links')]
final class BookingLinkController extends ApiBase
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly GuestInvites $invites) {}

    #[Route('', methods: ['GET'])]
    public function list(Request $r): JsonResponse
    {
        $me = $this->me();
        $now = new \DateTimeImmutable();
        $open = [];
        $booked = [];
        foreach ($this->em->getRepository(BookingLink::class)->findBy(['owner' => $me], ['createdAt' => 'DESC']) as $l) {
            if (null !== $l->getBookedAt()) {
                if (null !== $l->getEvent() && null === $l->getEvent()->getCancelledAt() && $l->getEvent()->getEndsAt() >= $now) {
                    $booked[] = $this->linkJson($l, $r);
                }
            } elseif ($l->isOpen($now)) {
                $open[] = $this->linkJson($l, $r);
            }
        }
        usort($booked, static fn (array $a, array $b) => strcmp((string) $a['start'], (string) $b['start']));

        return new JsonResponse(['open' => $open, 'booked' => $booked, 'mailbox' => [] !== $this->invites->accounts($me)]);
    }

    #[Route('', methods: ['POST'])]
    public function create(Request $r): JsonResponse
    {
        $b = $this->body($r);
        $kind = (string) ($b['kind'] ?? 'video');
        $location = trim((string) ($b['location'] ?? ''));
        if ('video' === $kind && '' !== $location && !preg_match('#^https?://\S+$#i', $location)) {
            return $this->fail('Der Videolink muss mit https:// beginnen.');
        }
        $l = new BookingLink($this->me(), (int) ($b['days'] ?? 14));
        $l->setTitle((string) ($b['title'] ?? ''));
        $l->setKind($kind);
        $l->setLocation('phone' === $l->getKind() ? '' : $location);
        $l->setDuration((int) ($b['duration'] ?? 30));
        $l->setBuffers((int) ($b['bufferBefore'] ?? 0), (int) ($b['bufferAfter'] ?? 0));
        $l->setLead((int) ($b['lead'] ?? 1440));
        $this->em->persist($l);
        $this->em->flush();

        return new JsonResponse($this->linkJson($l, $r), 201);
    }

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
        $ev = $l->getEvent();

        return [
            'id' => $l->getId(), 'title' => $l->getTitle(), 'kind' => $l->getKind(), 'location' => $l->getLocation(),
            'days' => $l->getDays(), 'duration' => $l->getDuration(), 'bufferBefore' => $l->getBufferBefore(), 'bufferAfter' => $l->getBufferAfter(), 'lead' => $l->getLead(),
            'url' => $r->getSchemeAndHttpHost().'/termin/'.$l->getToken(),
            'expires' => $l->getExpiresAt()->modify('-1 day')->format('Y-m-d'),
            'guest' => $l->getGuestName(), 'eventId' => $ev?->getId(), 'start' => $ev?->getStartsAt()->format('Y-m-d\TH:i'),
        ];
    }
}
