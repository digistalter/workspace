<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Event;
use App\Entity\Routine;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** Routinen: Vorlagen für Aufgaben, nur für die eigene Person. */
#[Route('/api/routines')]
final class RoutineController extends ApiBase
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    /** @return array<string, mixed> */
    private function routineJson(Routine $r): array
    {
        return ['id' => $r->getId(), 'name' => $r->getName(), 'minutes' => $r->getMinutes(), 'tasks' => $r->getTasks()];
    }

    #[Route('', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return new JsonResponse(array_map($this->routineJson(...), $this->em->getRepository(Routine::class)->findBy(['member' => $this->me()], ['name' => 'ASC'])));
    }

    /** Neue Routine, auf Wunsch aus einer bestehenden Aufgabe (eventId) */
    #[Route('', methods: ['POST'])]
    public function create(Request $r): JsonResponse
    {
        $b = $this->body($r);
        $me = $this->me();
        if (isset($b['eventId'])) {
            $e = $this->em->find(Event::class, (int) $b['eventId']);
            if (!$e instanceof Event || $e->getOwner() !== $me || 'task' !== $e->getKind()) {
                return $this->fail('Nur eigene Aufgaben lassen sich als Routine speichern.', 404);
            }
            $minutes = (int) round(($e->getEndsAt()->getTimestamp() - $e->getStartsAt()->getTimestamp()) / 60);
            $routine = new Routine($me, trim((string) ($b['name'] ?? '')) ?: $e->getTitle(), $e->isAllDay() ? 60 : $minutes);
            $routine->setTasks(array_map(static fn ($t) => (string) $t['t'], null !== $e->getTask() ? $e->blockItems($e->getStartsAt()) : $e->getTasks()));
        } else {
            $routine = new Routine($me, (string) ($b['name'] ?? ''), (int) ($b['minutes'] ?? 60));
            $routine->setTasks(array_map('strval', (array) ($b['tasks'] ?? [])));
        }
        $this->em->persist($routine);
        $this->em->flush();

        return new JsonResponse($this->routineJson($routine));
    }

    #[Route('/{id}', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function update(int $id, Request $r): JsonResponse
    {
        $routine = $this->own($id);
        $b = $this->body($r);
        if (isset($b['name'])) {
            $routine->setName((string) $b['name']);
        }
        if (isset($b['minutes'])) {
            $routine->setMinutes((int) $b['minutes']);
        }
        if (isset($b['tasks'])) {
            $routine->setTasks(array_map('strval', (array) $b['tasks']));
        }
        $this->em->flush();

        return new JsonResponse($this->routineJson($routine));
    }

    #[Route('/{id}', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(int $id): JsonResponse
    {
        $this->em->remove($this->own($id));
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    private function own(int $id): Routine
    {
        return $this->em->getRepository(Routine::class)->findOneBy(['id' => $id, 'member' => $this->me()]) ?? throw $this->createNotFoundException();
    }
}
