<?php

declare(strict_types=1);

namespace App\Controller;

use App\Calendar\Booking;
use App\Entity\BookingLink;
use App\Service\Avatars;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Öffentliche Buchungsseite eines Terminlinks: Tag wählen, Uhrzeit wählen, Angaben machen, buchen.
 * Gezeigt werden nur freie Zeiten, nichts aus dem Kalender selbst.
 */
final class BookingController extends AbstractController
{
    private const DAYS = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
    private const DAYS_LONG = ['Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];
    private const MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
    public const KIND_LABELS = ['video' => 'Videokonferenz', 'phone' => 'Rückruf', 'place' => 'Vor Ort'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Booking $booking,
        private readonly Avatars $avatars,
        #[Autowire(service: 'limiter.booking')] private readonly RateLimiterFactory $limiter,
    ) {}

    #[Route('/termin/{token}', name: 'booking', requirements: ['token' => '[a-f0-9]{24}'], methods: ['GET', 'POST'])]
    public function page(string $token, Request $r): Response
    {
        $l = $this->link($token);
        if (null === $l) {
            return $this->render('guest/booking.html.twig', ['gone' => true], new Response('', 410));
        }
        $slots = $this->booking->slots($l);
        $day = (string) $r->query->get('tag', '');
        $time = (string) $r->query->get('zeit', '');
        if (!isset($slots[$day])) {
            $day = (string) (array_key_first($slots) ?? '');
            $time = '';
        }
        if (!\in_array($time, $slots[$day] ?? [], true)) {
            $time = '';
        }
        $error = null;
        if ($r->isMethod('POST') && '' === $time) {
            $error = 'Diese Zeit ist inzwischen vergeben. Bitte wähle eine andere.';
        }
        $kinds = $l->getKinds();
        $form = ['first' => '', 'last' => '', 'email' => '', 'phone' => '', 'message' => '', 'kind' => 1 === \count($kinds) ? $kinds[0] : ''];
        if ($r->isMethod('POST') && '' !== $time) {
            foreach ($form as $k => $_) {
                $form[$k] = trim((string) $r->request->get($k, ''));
            }
            if (!$this->isCsrfTokenValid('booking'.$token, (string) $r->request->get('_token'))) {
                $error = 'Die Seite war zu lange offen. Bitte versuche es noch einmal.';
            } elseif ('' !== (string) $r->request->get('website', '')) {
                $error = 'Das hat nicht geklappt.';
            } elseif (!$this->limiter->create((string) $r->getClientIp())->consume()->isAccepted()) {
                $error = 'Zu viele Versuche. Bitte versuche es später noch einmal.';
            } elseif (!$l->offers($form['kind'])) {
                $error = 'Bitte wähle, wie der Termin stattfinden soll.';
            } elseif ('' === $form['first'] || '' === $form['last'] || !filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
                $error = 'Bitte gib Vorname, Nachname und eine gültige E-Mail-Adresse an.';
            } elseif ('phone' === $form['kind'] && !preg_match('/^\+?[\d\s\/()-]{6,}$/', $form['phone'])) {
                $error = 'Bitte gib eine Telefonnummer an, unter der du erreichbar bist.';
            } else {
                $form['first'] = mb_substr($form['first'], 0, 60);
                $form['last'] = mb_substr($form['last'], 0, 60);
                $res = $this->booking->book($l, $day, $time, $form, $r->getSchemeAndHttpHost());
                if (\is_string($res)) {
                    $error = $res;
                    $slots = $this->booking->slots($l);
                    if (!\in_array($time, $slots[$day] ?? [], true)) {
                        $time = '';
                    }
                } else {
                    [$ev, $mailed] = $res;

                    return $this->render('guest/booking.html.twig', $this->base($l) + [
                        'gone' => false, 'done' => true, 'mailed' => $mailed, 'email' => $form['email'],
                        'when' => $this->longDay($ev->getStartsAt()).', '.$ev->getStartsAt()->format('H:i').'–'.$ev->getEndsAt()->format('H:i').' Uhr',
                        'how' => Booking::howHtml($l, $form['kind'], $form['phone']),
                    ]);
                }
            }
        }
        $days = [];
        $now = new \DateTimeImmutable('today');
        for ($d = $now; $d < $l->until(); $d = $d->modify('+1 day')) {
            $k = $d->format('Y-m-d');
            if (!\in_array((int) $d->format('N') - 1, $l->getOwner()->getWorkdays(), true)) {
                continue;
            }
            $days[] = ['key' => $k, 'wd' => self::DAYS[(int) $d->format('N') - 1], 'n' => $d->format('j'), 'free' => isset($slots[$k])];
        }

        return $this->render('guest/booking.html.twig', $this->base($l) + [
            'gone' => false, 'done' => false, 'days' => $days, 'day' => $day, 'time' => $time, 'times' => $slots[$day] ?? [],
            'dayLabel' => '' !== $day ? $this->longDay(new \DateTimeImmutable($day)) : '',
            'end' => '' !== $time ? Booking::hm(Booking::minutes($time) + $l->getDuration()) : '',
            'error' => $error, 'form' => $form,
        ]);
    }

    /** Bild der Person, solange der Link gilt */
    #[Route('/termin/{token}/bild', name: 'booking_avatar', requirements: ['token' => '[a-f0-9]{24}'], methods: ['GET'])]
    public function avatar(string $token): Response
    {
        $m = $this->em->getRepository(BookingLink::class)->findOneBy(['token' => $token])?->getOwner();
        if (null === $m || null === $m->getAvatar() || !is_file($this->avatars->path($m))) {
            throw $this->createNotFoundException();
        }
        $res = new BinaryFileResponse($this->avatars->path($m), 200, ['Content-Type' => 'image/jpeg', 'X-Content-Type-Options' => 'nosniff']);
        $res->setPrivate();
        $res->setMaxAge(3600);

        return $res;
    }

    private function link(string $token): ?BookingLink
    {
        return $this->em->getRepository(BookingLink::class)->findOneBy(['token' => $token]);
    }

    /** @return array<string, mixed> */
    private function base(BookingLink $l): array
    {
        $m = $l->getOwner();

        return [
            'token' => $l->getToken(), 'title' => '' !== $l->getTitle() ? $l->getTitle() : 'Termin',
            'kinds' => array_map(static fn (string $k) => ['k' => $k, 'label' => self::KIND_LABELS[$k]], $l->getKinds()),
            'duration' => $l->getDuration(), 'place' => $l->offers('place') ? $l->getAddress() : '',
            'host' => $m->getName(), 'initial' => mb_strtoupper(mb_substr($m->getName(), 0, 1)), 'color' => $m->getColor(),
            'photo' => null !== $m->getAvatar() ? $m->getAvatar() : null,
        ];
    }

    private function longDay(\DateTimeImmutable $d): string
    {
        return self::DAYS_LONG[(int) $d->format('N') - 1].', '.$d->format('j').'. '.self::MONTHS[(int) $d->format('n') - 1];
    }
}
