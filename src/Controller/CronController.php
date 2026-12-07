<?php

declare(strict_types=1);

namespace App\Controller;

use App\Cron\CronRunner;
use App\Install\InstallState;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/** Geschützte Cron-Adresse: Der Cronjob des Anbieters ruft sie jede Minute auf. */
final class CronController
{
    #[Route('/cron/{secret}', name: 'cron', requirements: ['secret' => '[a-f0-9]{32}'])]
    public function __invoke(string $secret, InstallState $state, CronRunner $runner): JsonResponse
    {
        if (!hash_equals($state->cronSecret(), $secret)) {
            throw new NotFoundHttpException();
        }
        ignore_user_abort(true);
        set_time_limit(CronRunner::BUDGET_SECONDS + 15);

        return new JsonResponse($runner->tick());
    }
}
