<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Member;
use App\Entity\Note;
use App\Entity\NoteShare;
use App\Entity\Task;
use App\Notes\NoteContent;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** Notizen: privat oder geteilt; teilen und löschen darf nur, wer sie angelegt hat. */
#[Route('/api/notes')]
final class NoteController extends ApiBase
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly NoteContent $content) {}

    #[Route('', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $me = $this->me();
        $notes = $this->visible($me);
        $shares = $this->sharesOf($notes);

        return new JsonResponse(array_map(fn (Note $n) => $this->noteJson($n, $me, $shares[$n->getId()] ?? [], false), $notes));
    }

    /** Für die Schnellsuche (Strg+K): Titel und Text */
    #[Route('/search', methods: ['GET'])]
    public function search(Request $r): JsonResponse
    {
        $me = $this->me();
        $q = mb_strtolower(trim((string) $r->query->get('q')));
        if (mb_strlen($q) < 2) {
            return new JsonResponse([]);
        }
        $hits = array_values(array_filter($this->visible($me), static fn (Note $n) => str_contains(mb_strtolower($n->getTitle().' '.NoteContent::text($n->getBody())), $q)));

        return new JsonResponse(array_map(fn (Note $n) => $this->noteJson($n, $me, [], false), \array_slice($hits, 0, 8)));
    }

    /** Personen im Workspace zum Teilen */
    #[Route('/people', methods: ['GET'])]
    public function people(): JsonResponse
    {
        return new JsonResponse(array_map(static fn (Member $m) => ['id' => $m->getId(), 'name' => $m->getName(), 'first' => $m->getFirstName(), 'color' => $m->getColor(), 'avatar' => $m->getAvatar()],
            $this->em->getRepository(Member::class)->findBy([], ['name' => 'ASC'])));
    }

    #[Route('/{id}', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id): JsonResponse
    {
        $me = $this->me();
        $n = $this->note($id, $me);

        // Aufgaben, an denen die Notiz hängt (nur solche, an denen ich beteiligt bin)
        $tasks = $this->em->createQueryBuilder()->select('t')->from(Task::class, 't')->join('t.notes', 'n')->where('n = :n')->setParameter('n', $n)->getQuery()->getResult();
        $tasks = array_values(array_map(static fn (Task $t) => ['id' => $t->getId(), 'title' => $t->getTitle()], array_filter($tasks, static fn (Task $t) => $t->involves($me))));

        return new JsonResponse($this->noteJson($n, $me, $this->sharesOf([$n])[$n->getId()] ?? [], true) + ['tasks' => $tasks]);
    }

    #[Route('', methods: ['POST'])]
    public function create(Request $r): JsonResponse
    {
        $me = $this->me();
        $b = $this->body($r);
        $n = new Note($me);
        $n->change($me, (string) ($b['title'] ?? ''), '');
        $n->release($me);
        $this->em->persist($n);
        $this->em->flush();

        return new JsonResponse($this->noteJson($n, $me, [], true));
    }

    /** Inhalt speichern; schreibt gerade jemand anderes oder ist der Stand veraltet, wird abgelehnt */
    #[Route('/{id}', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function update(int $id, Request $r): JsonResponse
    {
        $me = $this->me();
        $n = $this->note($id, $me);
        $b = $this->body($r);
        $other = $n->editingOther($me);
        if (null !== $other || (int) ($b['version'] ?? 0) !== $n->getVersion()) {
            return new JsonResponse(['error' => null !== $other ? $other->getFirstName().' schreibt gerade in dieser Notiz.' : 'Die Notiz wurde inzwischen geändert.',
                'note' => $this->noteJson($n, $me, $this->sharesOf([$n])[$n->getId()] ?? [], true)], 409);
        }
        $n->change($me, isset($b['title']) ? (string) $b['title'] : null, isset($b['body']) ? $this->content->clean((string) $b['body'], $n) : null);
        $this->em->flush();

        return new JsonResponse(['version' => $n->getVersion(), 'updatedAt' => $n->getUpdatedAt()->format(DATE_ATOM)]);
    }

    /** Fertig mit Schreiben: für die anderen sofort wieder frei */
    #[Route('/{id}/release', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function release(int $id): JsonResponse
    {
        $me = $this->me();
        $this->note($id, $me)->release($me);
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/{id}/share', methods: ['PUT'], requirements: ['id' => '\d+'])]
    public function share(int $id, Request $r): JsonResponse
    {
        if (null !== ($stop = $this->teamOnly())) {
            return $stop;
        }
        $me = $this->me();
        $n = $this->note($id, $me);
        if ($n->getOwner() !== $me) {
            return $this->fail('Teilen kann nur, wer die Notiz angelegt hat.', 403);
        }
        $b = $this->body($r);
        $n->setSharedAll(!empty($b['all']));
        $ids = $n->isSharedAll() ? [] : array_values(array_diff(array_map('intval', (array) ($b['members'] ?? [])), [$me->getId()]));
        foreach ($this->em->getRepository(NoteShare::class)->findBy(['note' => $n]) as $s) {
            if (\in_array($s->getMember()->getId(), $ids, true)) {
                $ids = array_values(array_diff($ids, [$s->getMember()->getId()]));
            } else {
                $this->em->remove($s);
            }
        }
        foreach ($ids as $mid) {
            if ($m = $this->em->find(Member::class, $mid)) {
                $this->em->persist(new NoteShare($n, $m));
            }
        }
        $this->em->flush();

        return new JsonResponse($this->noteJson($n, $me, $this->sharesOf([$n])[$n->getId()] ?? [], true));
    }

    #[Route('/{id}', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(int $id): JsonResponse
    {
        $me = $this->me();
        $n = $this->note($id, $me);
        if ($n->getOwner() !== $me) {
            return $this->fail('Löschen kann nur, wer die Notiz angelegt hat.', 403);
        }
        $this->content->removeImages($n);
        $this->em->remove($n);
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    /** Bild einfügen (hochgeladen, eingefügt oder hineingezogen) */
    #[Route('/{id}/images', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function upload(int $id, Request $r): JsonResponse
    {
        $n = $this->note($id, $this->me());
        $data = (string) ($this->body($r)['image'] ?? '');
        if (!preg_match('#^data:image/(jpeg|png|gif|webp);base64,([A-Za-z0-9+/=]+)$#', $data, $m)) {
            return $this->fail('Dieses Bild lässt sich nicht verwenden. Möglich sind JPEG, PNG, GIF und WebP.');
        }
        try {
            return new JsonResponse(['src' => $this->content->saveImage($n, (string) base64_decode($m[2], true))]);
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage());
        }
    }

    #[Route('/{id}/images/{name}', methods: ['GET'], requirements: ['id' => '\d+', 'name' => '[a-f0-9]{24}\.(jpg|png|gif|webp)'])]
    public function image(int $id, string $name): Response
    {
        $n = $this->note($id, $this->me());
        $path = $this->content->imagePath($n, $name) ?? throw $this->createNotFoundException();
        $r = new BinaryFileResponse($path, 200, ['Content-Type' => NoteContent::MIME[pathinfo($name, \PATHINFO_EXTENSION)], 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox"]);
        $r->setPrivate();
        $r->setMaxAge(31536000);
        $r->headers->addCacheControlDirective('immutable');

        return $r;
    }

    /** @return list<Note> eigene, für alle geteilte und mit mir geteilte, zuletzt geänderte zuerst */
    private function visible(Member $me): array
    {
        return $this->em->createQueryBuilder()->select('n')->from(Note::class, 'n')
            ->leftJoin(NoteShare::class, 's', 'WITH', 's.note = n AND s.member = :me')
            ->where('n.owner = :me OR n.sharedAll = true OR s.id IS NOT NULL')
            ->setParameter('me', $me)->orderBy('n.updatedAt', 'DESC')->getQuery()->getResult();
    }

    private function note(int $id, Member $me): Note
    {
        $n = $this->em->find(Note::class, $id);
        $ok = null !== $n && ($n->getOwner() === $me || $n->isSharedAll()
            || null !== $this->em->getRepository(NoteShare::class)->findOneBy(['note' => $n, 'member' => $me]));
        if (!$ok) {
            throw $this->createNotFoundException();
        }

        return $n;
    }

    /**
     * @param list<Note> $notes
     *
     * @return array<int, list<int>> Notiz → Personen, mit denen sie einzeln geteilt ist
     */
    private function sharesOf(array $notes): array
    {
        if (!$notes) {
            return [];
        }
        $out = [];
        foreach ($this->em->getRepository(NoteShare::class)->findBy(['note' => $notes]) as $s) {
            $out[(int) $s->getNote()->getId()][] = (int) $s->getMember()->getId();
        }

        return $out;
    }

    /**
     * @param list<int> $with
     *
     * @return array<string, mixed>
     */
    private function noteJson(Note $n, Member $me, array $with, bool $full): array
    {
        $editing = $n->editingOther($me);
        $body = $n->getBody();

        return [
            'id' => $n->getId(), 'title' => $n->getTitle(), 'owner' => $n->getOwner()->getId(), 'mine' => $n->getOwner() === $me,
            'all' => $n->isSharedAll(), 'with' => $with, 'shared' => $n->isSharedAll() || [] !== $with,
            'version' => $n->getVersion(), 'updatedAt' => $n->getUpdatedAt()->format(DATE_ATOM),
            'updatedBy' => $n->getUpdatedBy()?->getId(), 'updatedByName' => $n->getUpdatedBy()?->getFirstName(),
            'editing' => $editing ? ['id' => $editing->getId(), 'name' => $editing->getFirstName()] : null,
        ] + ($full ? ['body' => NoteContent::html($body)] : ['preview' => mb_substr(NoteContent::text($body), 0, 140)]);
    }
}
