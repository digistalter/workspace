<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Member;
use App\Entity\WorkspaceSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Liefert die Oberfläche aus; alles Weitere lädt sie über /api. */
final class AppController extends AbstractController
{
    #[Route('/', name: 'app_home')]
    #[Route('/{path}', name: 'app_spa', requirements: ['path' => '(mail|kalender|aufgaben|kontakte|notizen|einstellungen)(/.*)?'], priority: -10)]
    public function index(EntityManagerInterface $em, \App\Service\Team $team): Response
    {
        /** @var Member $me */
        $me = $this->getUser();
        $ws = $em->find(WorkspaceSettings::class, 1);

        return $this->render('app.html.twig', [
            'boot' => [
                'workspace' => $ws?->getName() ?? 'Workspace',
                'single' => $team->isSingle(),
                'me' => ['id' => $me->getId(), 'name' => $me->getName(), 'first' => $me->getFirstName(), 'login' => $me->getLogin(), 'color' => $me->getColor(), 'avatar' => $me->getAvatar(), 'role' => $me->getRole(), 'tourSeen' => $me->isTourSeen()],
            ],
        ]);
    }
}
