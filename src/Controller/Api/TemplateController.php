<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Calendar\TaskView;
use App\Entity\Task;
use App\Entity\TaskTemplate;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** Vorlagen: wiederkehrende Abläufe, je Person. Daraus entsteht bei Bedarf eine Aufgabe. */
#[Route('/api/templates')]
final class TemplateController extends ApiBase
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly TaskView $view) {}

    #[Route('', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $list = $this->em->getRepository(TaskTemplate::class)->findBy(['member' => $this->me()], ['title' => 'ASC']);

        return new JsonResponse(array_map(self::tplJson(...), $list));
    }

    /** Neue Vorlage, leer oder aus einer Aufgabe (fromTask) */
    #[Route('', methods: ['POST'])]
    public function create(Request $r): JsonResponse
    {
        $b = $this->body($r);
        $me = $this->me();
        if (isset($b['fromTask'])) {
            $t = $this->em->find(Task::class, (int) $b['fromTask']);
            if (!$t instanceof Task || !$t->involves($me)) {
                return $this->fail('Diese Aufgabe gibt es nicht.', 404);
            }
            $tpl = new TaskTemplate($me, $t->getTitle());
            $tpl->setNote($t->getNote());
            $tpl->setItems(array_column($t->getItems(), 't'));
        } else {
            $tpl = new TaskTemplate($me, (string) ($b['title'] ?? ''));
            $this->apply($tpl, $b);
        }
        $this->em->persist($tpl);
        $this->em->flush();

        return new JsonResponse(self::tplJson($tpl));
    }

    #[Route('/{id}', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function update(int $id, Request $r): JsonResponse
    {
        $tpl = $this->own($id);
        $this->apply($tpl, $this->body($r));
        $this->em->flush();

        return new JsonResponse(self::tplJson($tpl));
    }

    #[Route('/{id}', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(int $id): JsonResponse
    {
        $this->em->remove($this->own($id));
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    /** Aus der Vorlage eine Aufgabe für mich machen (optional mit Fälligkeit) */
    #[Route('/{id}/use', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function use(int $id, Request $r): JsonResponse
    {
        $tpl = $this->own($id);
        $b = $this->body($r);
        $me = $this->me();
        $t = new Task($me, $me, $tpl->getTitle());
        $t->setNote($tpl->getNote());
        $t->setItems(array_map(static fn ($x) => ['t' => $x], $tpl->getItems()), false, $me);
        $due = isset($b['due']) ? \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $b['due']) : false;
        $t->setSchedule(false !== $due ? 'due' : 'open', false !== $due ? $due : null);
        $this->em->persist($t);
        $this->em->flush();

        return new JsonResponse($this->view->json($t, $me, []));
    }

    /** @param array<string, mixed> $b */
    private function apply(TaskTemplate $tpl, array $b): void
    {
        if (isset($b['title'])) {
            $tpl->setTitle((string) $b['title']);
        }
        if (isset($b['note'])) {
            $tpl->setNote((string) $b['note']);
        }
        if (isset($b['items']) && \is_array($b['items'])) {
            $tpl->setItems($b['items']);
        }
    }

    private function own(int $id): TaskTemplate
    {
        $tpl = $this->em->find(TaskTemplate::class, $id);
        if (!$tpl instanceof TaskTemplate || $tpl->getMember() !== $this->me()) {
            throw $this->createNotFoundException();
        }

        return $tpl;
    }

    /** @return array<string, mixed> */
    private static function tplJson(TaskTemplate $t): array
    {
        return ['id' => $t->getId(), 'title' => $t->getTitle(), 'note' => $t->getNote(), 'items' => $t->getItems()];
    }
}
