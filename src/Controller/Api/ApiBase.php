<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Member;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

abstract class ApiBase extends AbstractController
{
    protected function me(): Member
    {
        $u = $this->getUser();
        if (!$u instanceof Member) {
            throw $this->createAccessDeniedException();
        }

        return $u;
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
