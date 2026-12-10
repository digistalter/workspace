<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\Member;
use App\Entity\WorkspaceSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

abstract class ApiBase extends AbstractController
{
    public static function getSubscribedServices(): array
    {
        return parent::getSubscribedServices() + [EntityManagerInterface::class => EntityManagerInterface::class];
    }

    protected function me(): Member
    {
        $u = $this->getUser();
        if (!$u instanceof Member) {
            throw $this->createAccessDeniedException();
        }

        return $u;
    }

    protected function workspaceSettings(): WorkspaceSettings
    {
        /** @var EntityManagerInterface $em */
        $em = $this->container->get(EntityManagerInterface::class);

        return $em->find(WorkspaceSettings::class, 1) ?? new WorkspaceSettings();
    }

    protected function isSingle(): bool
    {
        return $this->workspaceSettings()->isSingle();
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
