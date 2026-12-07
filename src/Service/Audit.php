<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\AuditEntry;
use App\Entity\Member;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/** Schreibt Anmeldungen und Admin-Aktionen ins Protokoll. */
final class Audit
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly RequestStack $stack) {}

    public function log(?Member $member, string $event, string $detail = ''): void
    {
        $r = $this->stack->getMainRequest();
        $this->em->persist(new AuditEntry($member, $event, $detail, $r?->getClientIp() ?? '', (string) $r?->headers->get('User-Agent', '')));
        $this->em->flush();
    }
}
