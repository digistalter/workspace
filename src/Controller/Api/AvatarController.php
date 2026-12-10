<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\MailAccount;
use App\Entity\Member;
use App\Service\Avatars;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Eigenes Bild hochladen und entfernen; Bilder der anderen im Workspace abrufen. */
final class AvatarController extends ApiBase
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Avatars $avatars) {}

    #[Route('/api/account/avatar', methods: ['POST'])]
    public function upload(Request $req): JsonResponse
    {
        $data = (string) ($this->body($req)['image'] ?? '');
        if (!preg_match('#^data:image/jpeg;base64,([A-Za-z0-9+/=]+)$#', $data, $m)) {
            return $this->fail('Dieses Bild lässt sich nicht verwenden.');
        }
        $me = $this->me();
        try {
            $this->avatars->save($me, (string) base64_decode($m[1], true));
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage());
        }
        $this->em->flush();

        return new JsonResponse(['avatar' => $me->getAvatar()]);
    }

    #[Route('/api/account/avatar', methods: ['DELETE'])]
    public function remove(): JsonResponse
    {
        $me = $this->me();
        $this->avatars->remove($me);
        $this->em->flush();

        return new JsonResponse(['avatar' => null]);
    }

    /** Bild eines gemeinsamen Postfachs: legt der Admin fest */
    #[Route('/api/admin/shared/{id}/avatar', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function uploadBox(int $id, Request $req): JsonResponse
    {
        if (null !== ($stop = $this->teamOnly())) {
            return $stop;
        }
        $box = $this->box($id);
        $data = (string) ($this->body($req)['image'] ?? '');
        if (!preg_match('#^data:image/jpeg;base64,([A-Za-z0-9+/=]+)$#', $data, $m)) {
            return $this->fail('Dieses Bild lässt sich nicht verwenden.');
        }
        try {
            $this->avatars->save($box, (string) base64_decode($m[1], true));
        } catch (\RuntimeException $e) {
            return $this->fail($e->getMessage());
        }
        $this->em->flush();

        return new JsonResponse(['avatar' => $box->getAvatar()]);
    }

    #[Route('/api/admin/shared/{id}/avatar', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function removeBox(int $id): JsonResponse
    {
        if (null !== ($stop = $this->teamOnly())) {
            return $stop;
        }
        $box = $this->box($id);
        $this->avatars->remove($box);
        $this->em->flush();

        return new JsonResponse(['avatar' => null]);
    }

    #[Route('/api/avatar/{id}', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id): Response
    {
        return $this->picture($this->em->find(Member::class, $id));
    }

    #[Route('/api/box-avatar/{id}', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function showBox(int $id): Response
    {
        return $this->picture($this->em->getRepository(MailAccount::class)->findOneBy(['id' => $id, 'kind' => MailAccount::SHARED]));
    }

    private function box(int $id): MailAccount
    {
        return $this->em->getRepository(MailAccount::class)->findOneBy(['id' => $id, 'kind' => MailAccount::SHARED]) ?? throw $this->createNotFoundException();
    }

    private function picture(Member|MailAccount|null $m): Response
    {
        if (null === $m || null === $m->getAvatar() || !is_file($this->avatars->path($m))) {
            throw $this->createNotFoundException();
        }
        $r = new BinaryFileResponse($this->avatars->path($m), 200, ['Content-Type' => 'image/jpeg', 'X-Content-Type-Options' => 'nosniff']);
        $r->setPrivate();
        $r->setMaxAge(31536000);
        $r->headers->addCacheControlDirective('immutable');

        return $r;
    }
}
