<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Calendar\Subscriptions;
use App\Entity\Subscription;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** Abonnierte Kalender der eigenen Person: prüfen, abonnieren, umbenennen, entfernen, aktualisieren. */
#[Route('/api/subscriptions')]
final class SubscriptionController extends ApiBase
{
    public const COLORS = ['#2a9db0', '#7a6ff0', '#5f8f3a', '#c2457a', '#8a6a4f', '#3b82c4', '#e8a33d', '#2e9d76'];

    public function __construct(private readonly EntityManagerInterface $em, private readonly Subscriptions $subs) {}

    /** @return array<string, mixed> */
    private function subJson(Subscription $s): array
    {
        return ['id' => $s->getId(), 'name' => $s->getName(), 'color' => $s->getColor(), 'url' => $s->getUrl(), 'error' => $s->getError(), 'fetchedAt' => $s->getFetchedAt()?->format(DATE_ATOM)];
    }

    #[Route('', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return new JsonResponse(array_map($this->subJson(...), $this->em->getRepository(Subscription::class)->findBy(['member' => $this->me()], ['id' => 'ASC'])));
    }

    /** Link prüfen, bevor abonniert wird: Name und Zahl der Einträge */
    #[Route('/preview', methods: ['POST'])]
    public function preview(Request $r): JsonResponse
    {
        try {
            $res = $this->subs->fetch((string) ($this->body($r)['url'] ?? ''));
        } catch (\Throwable $e) {
            return $this->fail($e instanceof \RuntimeException ? $e->getMessage() : 'Der Kalender ließ sich nicht abrufen.');
        }

        return new JsonResponse(['name' => $res['name'], 'count' => \count($res['events'])]);
    }

    #[Route('', methods: ['POST'])]
    public function create(Request $r): JsonResponse
    {
        $b = $this->body($r);
        $me = $this->me();
        $url = Subscriptions::normalize((string) ($b['url'] ?? ''));
        try {
            $res = $this->subs->fetch($url);
        } catch (\Throwable $e) {
            return $this->fail($e instanceof \RuntimeException ? $e->getMessage() : 'Der Kalender ließ sich nicht abrufen.');
        }
        $used = array_map(static fn (Subscription $s) => $s->getColor(), $this->em->getRepository(Subscription::class)->findBy(['member' => $me]));
        $color = (string) ($b['color'] ?? '') ?: (array_values(array_diff(self::COLORS, $used))[0] ?? self::COLORS[0]);
        $s = new Subscription($me, $url, trim((string) ($b['name'] ?? '')) ?: ($res['name'] ?: 'Kalender'), self::COLORS[0]);
        $s->setColor($color);
        $this->em->persist($s);
        $this->em->flush();
        $this->subs->store($s, $res['events']);
        $s->fetched($res['etag']);
        $this->em->flush();

        return new JsonResponse($this->subJson($s));
    }

    #[Route('/{id}', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function update(int $id, Request $r): JsonResponse
    {
        $s = $this->own($id);
        $b = $this->body($r);
        if (isset($b['name'])) {
            $s->setName((string) $b['name']);
        }
        if (isset($b['color'])) {
            $s->setColor((string) $b['color']);
        }
        $this->em->flush();

        return new JsonResponse($this->subJson($s));
    }

    #[Route('/{id}', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(int $id): JsonResponse
    {
        $this->em->remove($this->own($id));
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    /** Beim Öffnen des Kalenders: Abos aktualisieren, die älter als 30 Minuten sind */
    #[Route('/refresh', methods: ['POST'])]
    public function refresh(): JsonResponse
    {
        return new JsonResponse(['refreshed' => $this->subs->refreshDue($this->me())]);
    }

    private function own(int $id): Subscription
    {
        return $this->em->getRepository(Subscription::class)->findOneBy(['id' => $id, 'member' => $this->me()]) ?? throw $this->createNotFoundException();
    }
}
