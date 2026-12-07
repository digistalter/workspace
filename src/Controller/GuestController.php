<?php

declare(strict_types=1);

namespace App\Controller;

use App\Calendar\GuestInvites;
use App\Entity\BookingLink;
use App\Entity\EventGuest;
use App\Entity\WorkspaceSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Antwortseite für Gäste außerhalb des Workspace (Link aus der Einladung).
 * Gespeichert wird erst nach einem Klick auf der Seite, nicht schon beim Aufruf des Links.
 */
final class GuestController extends AbstractController
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly GuestInvites $invites) {}

    #[Route('/antwort/{token}', name: 'guest_answer', requirements: ['token' => '[a-f0-9]{32}'], methods: ['GET', 'POST'])]
    public function answer(string $token, Request $r): Response
    {
        $g = $this->em->getRepository(EventGuest::class)->findOneBy(['tokenHash' => EventGuest::hash($token)]);
        $ev = $g?->getEvent();
        $ws = $this->em->find(WorkspaceSettings::class, 1)?->getName() ?? 'Workspace';
        if (null === $g || null === $ev || null !== $ev->getCancelledAt()) {
            $booking = null !== $ev && null !== $this->em->getRepository(BookingLink::class)->findOneBy(['event' => $ev]);

            return $this->render('guest/answer.html.twig', ['gone' => true, 'booking' => $booking, 'ws' => $ws], new Response('', 410));
        }
        $saved = false;
        if ($r->isMethod('POST') && $this->isCsrfTokenValid('guest'.$token, (string) $r->request->get('_token'))) {
            $g->respond((string) $r->request->get('status'));
            $booked = null !== $this->em->getRepository(BookingLink::class)->findOneBy(['event' => $ev]);
            if ($booked && 'no' === $g->getStatus()) {
                // Über einen Terminlink gebucht: Absage nimmt den Termin aus dem Kalender
                $ev->cancel();
                $this->invites->notifyOwner($ev, 'Abgesagt', ($g->getName() ?: $g->getEmail()).' hat den Termin abgesagt.', $r->getSchemeAndHttpHost());
            }
            $this->em->flush();
            $saved = true;
        }
        $pick = (string) $r->query->get('s', $g->getStatus());

        return $this->render('guest/answer.html.twig', [
            'gone' => false, 'ws' => $ws, 'token' => $token, 'saved' => $saved, 'pick' => \in_array($pick, ['yes', 'maybe', 'no'], true) ? $pick : '',
            'title' => $ev->getTitle(), 'when' => $this->invites->when($ev), 'location' => $ev->getLocation(),
            'booking' => null !== $this->em->getRepository(BookingLink::class)->findOneBy(['event' => $ev]),
            'host' => $ev->getOwner()->getName(), 'status' => $g->getStatus(), 'name' => $g->getName() ?: $g->getEmail(),
        ]);
    }
}
