<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Member;
use App\Service\Team;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

abstract class ApiBase extends AbstractController
{
    public static function getSubscribedServices(): array
    {
        return parent::getSubscribedServices() + [Team::class => Team::class];
    }

    protected function me(): Member
    {
        $u = $this->getUser();
        if (!$u instanceof Member) {
            throw $this->createAccessDeniedException();
        }

        return $u;
    }

    /** Single, solange es nur eine Person gibt (Mitglieder und offene Einladungen) */
    protected function isSingle(): bool
    {
        /** @var Team $team */
        $team = $this->container->get(Team::class);

        return $team->isSingle();
    }

    /** Team-Funktionen gibt es bei Single nicht */
    protected function teamOnly(): ?JsonResponse
    {
        return $this->isSingle() ? $this->fail('Nur im Team möglich.', 409) : null;
    }

    /** @return array<string, mixed> */
    protected function body(Request $r): array
    {
        $d = json_decode($r->getContent() ?: '{}', true);

        return \is_array($d) ? $d : [];
    }

    protected function fail(string $message, int $status = 422): JsonResponse
    {
        return new JsonResponse(['error' => $message], $status);
    }

    /** @return array<string, mixed> */
    protected function memberJson(Member $m): array
    {
        return [
            'id' => $m->getId(), 'name' => $m->getName(), 'first' => $m->getFirstName(), 'login' => $m->getLogin(),
            'color' => $m->getColor(), 'avatar' => $m->getAvatar(), 'role' => $m->getRole(),
            'lastActive' => $m->getLastActiveAt()?->format(DATE_ATOM),
        ];
    }
}
