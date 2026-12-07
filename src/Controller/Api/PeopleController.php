<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\MailAccount;
use App\Entity\Member;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/** Personen im Workspace mit den Adressen ihrer persönlichen Postfächer, damit Mails und Kontakte das Profilbild zeigen */
final class PeopleController extends ApiBase
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    #[Route('/api/people', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $addresses = [];
        foreach ($this->em->getRepository(MailAccount::class)->findBy(['kind' => MailAccount::PROTECTED]) as $a) {
            if (null !== $a->getOwner()) {
                $addresses[(int) $a->getOwner()->getId()][] = $a->getAddress();
            }
        }

        return new JsonResponse(array_map(static fn (Member $m) => ['id' => $m->getId(), 'name' => $m->getName(), 'color' => $m->getColor(), 'avatar' => $m->getAvatar(), 'addresses' => $addresses[(int) $m->getId()] ?? []],
            $this->em->getRepository(Member::class)->findBy([], ['name' => 'ASC'])));
    }
}
