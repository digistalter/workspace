<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Contacts\ContactService;
use App\Entity\Contact;
use App\Entity\Member;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** Kontakte: privat oder für alle im Workspace, zusammenführen, löschen mit Rückgängig, Vorschläge beim Schreiben. */
#[Route('/api/contacts')]
final class ContactController extends ApiBase
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly ContactService $contacts, private readonly \App\Mail\MailService $mail) {}

    #[Route('', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $me = $this->me();

        return new JsonResponse(array_map(fn ($x) => $this->contactJson($x['c'], $me, $x['dup']), $this->contacts->visible($me)));
    }

    /** @return array<string, mixed> */
    private function contactJson(Contact $c, Member $me, ?Contact $dup = null): array
    {
        return [
            'id' => $c->getId(), 'name' => $c->getName(), 'firstName' => $c->get('firstName'), 'lastName' => $c->get('lastName'), 'company' => $c->get('company'), 'address' => $c->getAddress(), 'phone' => $c->getPhone(), 'birthday' => $c->getBirthday(), 'note' => $c->getNote(),
            'shared' => $c->isShared(), 'auto' => $c->isAuto(), 'source' => $c->getSource(), 'bdayShow' => $c->isShared() ? $c->showsBirthdayFor($me) : true,
            'by' => $c->getUpdatedBy()?->getId(), 'byName' => $c->getUpdatedBy()?->getFirstName(), 'at' => $c->getUpdatedAt()->format(DATE_ATOM),
            'dup' => null === $dup ? null : ['id' => $dup->getId(), 'fields' => $this->contacts->diffs($c, $dup), 'values' => array_combine(Contact::FIELDS, array_map($dup->get(...), Contact::FIELDS))],
        ];
    }

    /** @param array<string, mixed> $b */
    private function check(array $b): ?string
    {
        if (isset($b['address']) && !filter_var(trim((string) $b['address']), FILTER_VALIDATE_EMAIL)) {
            return 'Bitte gib eine gültige E-Mail-Adresse ein.';
        }
        if (isset($b['birthday']) && '' !== trim((string) $b['birthday']) && null === Contact::parseBirthday((string) $b['birthday'])) {
            return 'Diesen Geburtstag gibt es nicht. Schreib ihn so: 14.03. oder 14.03.1990';
        }

        return null;
    }

    /** Gibt es die Adresse schon gemeinsam, kommt die Frage „zusammenführen“ */
    private function conflict(Contact $shared, Member $me): JsonResponse
    {
        return new JsonResponse(['error' => 'merge', 'shared' => $this->contactJson($shared, $me)], 409);
    }

    #[Route('', methods: ['POST'])]
    public function create(Request $r): JsonResponse
    {
        $b = $this->body($r);
        $me = $this->me();
        if (null !== ($e = $this->check($b + ['address' => '']))) {
            return $this->fail($e);
        }
        $addr = (string) $b['address'];
        if (null !== ($s = $this->contacts->find($me, $addr, true))) {
            return $this->conflict($s, $me);
        }
        if (null !== $this->contacts->find($me, $addr, false)) {
            return $this->fail('Diesen Kontakt gibt es schon.');
        }
        $shared = !empty($b['shared']) && !$this->isSingle();
        $c = $this->contacts->find($me, $addr, $shared, true) ?? new Contact($shared ? null : $me, $addr, (string) ($b['name'] ?? ''));
        $c->setDeleted(false);
        foreach (Contact::FIELDS as $f) {
            if (\array_key_exists($f, $b) || !\in_array($f, ['firstName', 'lastName', 'company'], true)) {
                $c->set($f, (string) ($b[$f] ?? ''), $me);
            }
        }
        if ($shared) {
            $c->setBirthdayFor($me, true);
        }
        $this->em->persist($c);
        $this->em->flush();

        return new JsonResponse($this->contactJson($c, $me));
    }

    #[Route('/{id}', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function update(int $id, Request $r): JsonResponse
    {
        $me = $this->me();
        $c = $this->contact($id);
        $b = $this->body($r);
        if (null !== ($e = $this->check($b))) {
            return $this->fail($e);
        }
        if (isset($b['bdayShow']) && $c->isShared()) {
            $c->setBirthdayFor($me, (bool) $b['bdayShow']);
        }
        // Teilen: gibt es die Adresse schon gemeinsam, erst zusammenführen
        if (!empty($b['shared']) && !$c->isShared() && !$this->isSingle()) {
            if (null !== ($s = $this->contacts->find($me, $c->getAddress(), true))) {
                return $this->conflict($s, $me);
            }
            $old = $this->contacts->find($me, $c->getAddress(), true, true);
            if (null !== $old) {
                $this->em->remove($old);
                $this->em->flush();
            }
            $c->setOwner(null);
            $c->setBirthdayFor($me, true);
        } elseif (isset($b['shared']) && !$b['shared'] && $c->isShared()) {
            $mine = $this->contacts->find($me, $c->getAddress(), false, true);
            if (null !== $mine) {
                $this->em->remove($mine);
                $this->em->flush();
            }
            $c->setOwner($me);
        }
        foreach (Contact::FIELDS as $f) {
            if (isset($b[$f]) && (string) $b[$f] !== $c->get($f)) {
                $c->set($f, (string) $b[$f], $me);
            }
        }
        $this->em->flush();

        return new JsonResponse($this->contactJson($c, $me));
    }

    /** Zusammenführen: je Angabe gemeinsam („sh“) oder die eigene („mine“) */
    #[Route('/{id}/merge', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function merge(int $id, Request $r): JsonResponse
    {
        $me = $this->me();
        $s = $this->contact($id);
        $b = $this->body($r);
        $mine = $this->contacts->find($me, $s->getAddress(), false, true);
        $values = (array) ($b['values'] ?? []);
        foreach ((array) ($b['pick'] ?? []) as $f => $w) {
            if ('mine' === $w && \in_array($f, Contact::FIELDS, true)) {
                $v = (string) ($values[$f] ?? $mine?->get($f) ?? '');
                if (null === $this->check([$f => $v])) {
                    $s->set($f, $v, $me);
                }
            }
        }
        if (null !== $mine) {
            $this->em->remove($mine);
        }
        $this->em->flush();

        return new JsonResponse($this->contactJson($s, $me));
    }

    #[Route('/{id}', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function remove(int $id): JsonResponse
    {
        $c = $this->contact($id);
        $c->setDeleted(true);
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/{id}/restore', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function restore(int $id): JsonResponse
    {
        $c = $this->contact($id, true);
        $c->setDeleted(false);
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    /**
     * Verlauf zum Kontakt: letzte Unterhaltungen aus den eigenen Postfächern (bei gemeinsamen Kontakten auch aus gemeinsamen),
     * kommende Termine und Termine des letzten Jahres, zu denen er als Gast eingeladen ist.
     */
    #[Route('/{id}/details', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function details(int $id): JsonResponse
    {
        $me = $this->me();
        $c = $this->contact($id);
        $addr = $c->getAddress();
        $mails = [];
        $start = microtime(true);
        foreach ($this->mail->accounts($me) as $a) {
            if ($a->isShared() && !$c->isShared()) {
                continue;
            }
            $g = $this->mail->gateway($a);
            try {
                $folders = $g->folders($a);
            } catch (\Throwable) {
                continue;
            }
            foreach ($folders as $f) {
                if (!\in_array($f['special'], ['in', 'se', 'ar'], true) || microtime(true) - $start > 6) {
                    continue;
                }
                try {
                    foreach (\App\Mail\Threads::group($g->list($a, $f['path'], 1, 10, 'all', $addr)['items']) as $t) {
                        $hit = mb_strtolower($t['fromAddr']) === $addr || \in_array($addr, array_map('mb_strtolower', array_column([...$t['to'], ...$t['cc']], 'addr')), true);
                        if ($hit) {
                            $mails[$a->getId().'|'.$t['thread']] ??= ['account' => $a->getId(), 'accountName' => $a->getName(), 'folder' => $f['path'], 'special' => $f['special'],
                                'thread' => $t['thread'], 'uids' => $t['uids'], 'uid' => $t['uid'], 'subject' => $t['subject'], 'from' => $t['from'], 'fromAddr' => $t['fromAddr'], 'to' => $t['to'],
                                'date' => $t['date'], 'seen' => $t['seen'], 'att' => $t['att'], 'count' => $t['count'], 'unreadCount' => $t['unreadCount'], 'messageId' => $t['messageId'], 'references' => $t['references']];
                        }
                    }
                } catch (\Throwable) {
                }
            }
        }
        $mails = array_values($mails);
        usort($mails, static fn ($x, $y) => strcmp($y['date'], $x['date']));
        // Kommende Termine mit diesem Gast, die ich sehe (eigene oder bei denen ich eingeladen bin)
        $events = [];
        $rows = $this->em->createQuery('SELECT e FROM '.\App\Entity\Event::class.' e JOIN '.\App\Entity\EventGuest::class.' g WITH g.event = e WHERE g.email = :addr AND e.cancelledAt IS NULL AND (e.endsAt >= :now OR e.recurrence <> :none) ORDER BY e.startsAt ASC')
            ->setParameters(['addr' => $addr, 'now' => new \DateTimeImmutable(), 'none' => ''])->setMaxResults(20)->getResult();
        foreach ($rows as $e) {
            /** @var \App\Entity\Event $e */
            $mine = $e->getOwner() === $me || null !== $this->em->getRepository(\App\Entity\EventAttendee::class)->findOneBy(['event' => $e, 'member' => $me]);
            $occ = \App\Calendar\Recurrence::occurrences($e, new \DateTimeImmutable('today'), new \DateTimeImmutable('+1 year'))[0] ?? null;
            if ($mine && null !== $occ) {
                $events[] = ['id' => $e->getId(), 'occ' => $occ[0]->format('Y-m-d'), 'title' => $e->getTitle(), 'start' => $occ[0]->format('Y-m-d\\TH:i'), 'allDay' => $e->isAllDay()];
            }
        }
        usort($events, static fn ($x, $y) => strcmp($x['start'], $y['start']));
        $events = \array_slice($events, 0, 5);
        // Vergangene Termine (einzelne, keine Serien) aus dem letzten Jahr
        $past = [];
        $rows = $this->em->createQuery('SELECT e FROM '.\App\Entity\Event::class.' e JOIN '.\App\Entity\EventGuest::class.' g WITH g.event = e WHERE g.email = :addr AND e.cancelledAt IS NULL AND e.recurrence = :none AND e.endsAt < :now AND e.startsAt >= :from ORDER BY e.startsAt DESC')
            ->setParameters(['addr' => $addr, 'now' => new \DateTimeImmutable(), 'from' => new \DateTimeImmutable('-1 year'), 'none' => ''])->setMaxResults(30)->getResult();
        foreach ($rows as $e) {
            /** @var \App\Entity\Event $e */
            $mine = $e->getOwner() === $me || null !== $this->em->getRepository(\App\Entity\EventAttendee::class)->findOneBy(['event' => $e, 'member' => $me]);
            if ($mine && \count($past) < 10) {
                $past[] = ['id' => $e->getId(), 'occ' => $e->getStartsAt()->format('Y-m-d'), 'title' => $e->getTitle(), 'start' => $e->getStartsAt()->format('Y-m-d\\TH:i'), 'allDay' => $e->isAllDay(), 'past' => true];
            }
        }

        return new JsonResponse(['mails' => \array_slice($mails, 0, 20), 'events' => [...$events, ...$past]]);
    }

    #[Route('/suggest', methods: ['GET'])]
    public function suggest(Request $r): JsonResponse
    {
        $q = mb_strtolower(trim((string) $r->query->get('q')));
        if ('' === $q) {
            return new JsonResponse([]);
        }
        $hits = [];
        foreach ($this->contacts->visible($this->me()) as $x) {
            $c = $x['c'];
            // Firma zählt mit, auch wenn der Kontakt eine Person ist
            $name = mb_strtolower(trim($c->getName().($c->getCompany() !== $c->getName() ? ' '.$c->getCompany() : '')));
            $rank = match (true) {
                str_starts_with($name, $q) || str_starts_with($c->getAddress(), $q) => 0,
                (bool) preg_match('/\b'.preg_quote($q, '/').'/u', $name) => 1,
                str_contains($name, $q) || str_contains($c->getAddress(), $q) => 2,
                default => 9,
            };
            if ($rank < 9) {
                $hits[] = [$rank, ['name' => $c->getName() === $c->getAddress() ? '' : $c->getName(), 'addr' => $c->getAddress()]];
            }
        }
        usort($hits, static fn ($a, $b) => $a[0] <=> $b[0] ?: strcasecmp($a[1]['name'], $b[1]['name']));

        return new JsonResponse(array_slice(array_column($hits, 1), 0, 6));
    }

    private function contact(int $id, bool $withDeleted = false): Contact
    {
        $c = $this->em->find(Contact::class, $id);
        if (!$c instanceof Contact || (!$c->isShared() && $c->getOwner() !== $this->me()) || (!$withDeleted && $c->isDeleted())) {
            throw $this->createNotFoundException();
        }

        return $c;
    }
}
