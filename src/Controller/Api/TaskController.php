<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Calendar\Blocks;
use App\Calendar\TaskView;
use App\Entity\Member;
use App\Entity\Note;
use App\Entity\NoteShare;
use App\Entity\Task;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** Aufgaben: anlegen, zuteilen, abhaken. Wann daran gearbeitet wird, steht in Arbeitsblöcken im Kalender. */
#[Route('/api/tasks')]
final class TaskController extends ApiBase
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly TaskView $view, private readonly Blocks $blocks) {}

    #[Route('', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return new JsonResponse($this->view->list($this->me()));
    }

    /** Ungelesene Hinweise (für Meldungen und den Punkt in der Navigation) */
    #[Route('/news', methods: ['GET'])]
    public function news(): JsonResponse
    {
        return new JsonResponse($this->view->news($this->me()));
    }

    #[Route('', methods: ['POST'])]
    public function create(Request $r): JsonResponse
    {
        $b = $this->body($r);
        $me = $this->me();
        if ('' === trim((string) ($b['title'] ?? ''))) {
            return $this->fail('Gib der Aufgabe einen Titel.');
        }
        $t = new Task($me, $this->person($b['assignee'] ?? null) ?? $me, (string) $b['title']);
        $error = $this->apply($t, $b);
        if (null !== $error) {
            return $this->fail($error);
        }
        $this->em->persist($t);
        $this->em->flush();

        return new JsonResponse($this->one($t));
    }

    #[Route('/{id}', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function update(int $id, Request $r): JsonResponse
    {
        $t = $this->task($id, true);
        $b = $this->body($r);
        // Titel, Termin und Zuteilung bestimmt, wer vergeben hat; die verantwortliche Person ändert Unteraufgaben und Notiz
        if (!$t->maySchedule($this->me())) {
            unset($b['title'], $b['mode'], $b['due'], $b['assignee']);
        }
        if (isset($b['title'])) {
            $t->setTitle((string) $b['title']);
        }
        if (\array_key_exists('assignee', $b) && null !== ($p = $this->person($b['assignee']))) {
            $t->setAssignee($p, $this->me());
        }
        $error = $this->apply($t, $b);
        if (null !== $error) {
            return $this->fail($error);
        }
        $t->touch();
        $this->em->flush();

        return new JsonResponse($this->one($t));
    }

    #[Route('/{id}', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(int $id): JsonResponse
    {
        $t = $this->task($id);
        if ($t->getOwner() !== $this->me()) {
            return $this->fail('Löschen kann nur, wer die Aufgabe angelegt hat.', 403);
        }
        // Aus Arbeitsblöcken verschwindet sie mit, die Blöcke selbst bleiben
        $this->em->remove($t);
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    /** Abhaken: index = Unteraufgabe oder 'all' */
    #[Route('/{id}/check', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function check(int $id, Request $r): JsonResponse
    {
        $t = $this->task($id);
        $b = $this->body($r);
        $index = 'all' === ($b['index'] ?? 'all') ? 'all' : (int) $b['index'];
        if (!$t->mayCheck($this->me(), $index)) {
            return $this->fail('Du kannst nur deine eigenen Unteraufgaben abhaken.', 403);
        }
        $t->check($index, isset($b['done']) ? (bool) $b['done'] : null, $this->me());
        $this->em->flush();

        return new JsonResponse($this->one($t));
    }

    /** Zuteilung annehmen: die Aufgabe oder einen Schritt (step = Kennung) */
    #[Route('/{id}/accept', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function accept(int $id, Request $r): JsonResponse
    {
        $t = $this->task($id);
        $b = $this->body($r);
        if (!$t->accept($this->me(), isset($b['step']) ? (int) $b['step'] : null)) {
            return $this->fail('Hier gibt es nichts anzunehmen.', 409);
        }
        $this->em->flush();

        return new JsonResponse($this->one($t));
    }

    /** Zuteilung ablehnen, mit Begründung: zurück an die vergebende Person (Schritt: an die Zuständige der Aufgabe) */
    #[Route('/{id}/decline', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function decline(int $id, Request $r): JsonResponse
    {
        $t = $this->task($id);
        $b = $this->body($r);
        $reason = trim((string) ($b['reason'] ?? ''));
        if ('' === $reason) {
            return $this->fail('Bitte schreib kurz, warum du ablehnst.');
        }
        $me = $this->me();
        $step = isset($b['step']) ? (int) $b['step'] : null;
        if (!$t->decline($me, $reason, $step)) {
            return $this->fail('Hier gibt es nichts abzulehnen.', 409);
        }
        // Wer abgelehnt hat, plant die Aufgabe (den Schritt) auch nicht mehr
        foreach ($this->blocks->ofTasks([$t])[$t->getId()] ?? [] as $p) {
            if ($p->getEvent()->getOwner() !== $me) {
                continue;
            }
            if (null === $step) {
                $this->em->remove($p);
            } elseif (null !== $p->getSteps()) {
                $rest = array_values(array_diff($p->getSteps(), [$step]));
                $rest ? $p->setSteps($rest) : $this->em->remove($p);
            }
        }
        $this->em->flush();
        // Abgelehnte Aufgabe sehe ich danach nicht mehr, wenn ich sonst nicht beteiligt bin
        if (!$t->involves($me)) {
            return new JsonResponse(['id' => $t->getId(), 'gone' => true]);
        }

        return new JsonResponse($this->one($t));
    }

    #[Route('/{id}/seen', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function seen(int $id): JsonResponse
    {
        $t = $this->task($id);
        if (null !== $t->newsFor($this->me())) {
            $t->markSeen($this->me());
            $this->em->flush();
        }

        return new JsonResponse(['ok' => true]);
    }

    /**
     * Notiz anhängen: vorhandene (note = ID) oder neue mit Titel (title). Eine neue Notiz wird mit allen Beteiligten geteilt.
     */
    #[Route('/{id}/notes', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function attach(int $id, Request $r): JsonResponse
    {
        $t = $this->task($id, true);
        $me = $this->me();
        $b = $this->body($r);
        if (isset($b['note'])) {
            $n = $this->em->find(Note::class, (int) $b['note']);
            $ok = $n instanceof Note && ($n->getOwner() === $me || $n->isSharedAll() || null !== $this->em->getRepository(NoteShare::class)->findOneBy(['note' => $n, 'member' => $me]));
            if (!$ok) {
                throw $this->createNotFoundException();
            }
        } else {
            $title = trim((string) ($b['title'] ?? ''));
            if ('' === $title) {
                return $this->fail('Gib der Notiz einen Titel.');
            }
            $n = new Note($me);
            $n->change($me, $title, '');
            $n->release($me);
            $this->em->persist($n);
            $others = [$t->getOwner(), $t->getAssignee()];
            foreach (array_filter(array_column($t->getItems(), 'who')) as $who) {
                $others[] = $this->em->find(Member::class, $who);
            }
            $seen = [];
            foreach ($others as $m) {
                if ($m instanceof Member && $m !== $me && !isset($seen[$m->getId()])) {
                    $seen[$m->getId()] = true;
                    $this->em->persist(new NoteShare($n, $m));
                }
            }
        }
        $t->attach($n, $me);
        $this->em->flush();

        return new JsonResponse($this->one($t));
    }

    #[Route('/{id}/notes/{note}', methods: ['DELETE'], requirements: ['id' => '\d+', 'note' => '\d+'])]
    public function detach(int $id, int $note): JsonResponse
    {
        $t = $this->task($id, true);
        foreach ($t->getNotes() as $n) {
            if ($n->getId() === $note) {
                $t->detach($n);
            }
        }
        $this->em->flush();

        return new JsonResponse($this->one($t));
    }

    /** @param array<string, mixed> $b */
    private function apply(Task $t, array $b): ?string
    {
        if (isset($b['note'])) {
            $t->setNote(mb_substr((string) $b['note'], 0, 5000));
        }
        // Aufwand trägt nur ein, wem die Aufgabe zugewiesen ist; mit Unteraufgaben steht er dort
        if (\array_key_exists('spent', $b) && [] === $t->getItems() && $t->getAssignee() === $this->me()) {
            $t->setSpent($b['spent']);
        }
        if (isset($b['mode'])) {
            $due = isset($b['due']) ? \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $b['due']) : false;
            if ('due' === $b['mode'] && false === $due) {
                return 'Gib an, bis wann die Aufgabe erledigt sein soll.';
            }
            $t->setSchedule((string) $b['mode'], false === $due ? null : $due);
        }
        if (isset($b['items']) && \is_array($b['items'])) {
            $ids = array_map(static fn (Member $m) => $m->getId(), $this->em->getRepository(Member::class)->findAll());
            $items = array_values(array_map(static fn ($x) => \is_array($x) ? $x : ['t' => (string) $x], $b['items']));
            foreach ($items as $i => $x) {
                if (isset($x['who']) && !\in_array((int) $x['who'], $ids, true)) {
                    $items[$i]['who'] = null;
                }
                // Aufwand eines Schritts nur von der zuständigen Person, sonst bleibt der bisherige
                if (($items[$i]['who'] ?? null) !== null ? (int) $items[$i]['who'] !== $this->me()->getId() : $t->getAssignee() !== $this->me()) {
                    unset($items[$i]['min']);
                }
            }
            // Wer neu einen Schritt bekommt, nimmt ihn an oder lehnt ab (und sieht einen Hinweis)
            $t->setItems($items, false, $this->me());
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function one(Task $t): array
    {
        return $this->view->json($t, $this->me(), $this->blocks->ofTasks([$t])[$t->getId()] ?? []);
    }

    private function task(int $id, bool $edit = false): Task
    {
        $t = $this->em->find(Task::class, $id);
        $me = $this->me();
        if (!$t instanceof Task || !$t->involves($me) || ($edit && $t->getOwner() !== $me && $t->getAssignee() !== $me)) {
            throw $this->createNotFoundException();
        }

        return $t;
    }

    private function person(mixed $id): ?Member
    {
        $m = null === $id ? null : $this->em->find(Member::class, (int) $id);

        return $m instanceof Member ? $m : null;
    }
}
