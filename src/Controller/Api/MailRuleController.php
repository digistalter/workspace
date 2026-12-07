<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\MailAccount;
use App\Entity\MailRule;
use App\Mail\MailRules;
use App\Mail\MailService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** Regeln je Postfach: eigene Postfächer jede Person für sich, gemeinsame nur der Admin. */
#[Route('/api/mail')]
final class MailRuleController extends ApiBase
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly MailService $mail, private readonly MailRules $rules) {}

    /** Alle Postfächer, deren Regeln ich festlegen darf */
    #[Route('/rules', methods: ['GET'])]
    public function all(): JsonResponse
    {
        $out = [];
        foreach ($this->mail->accounts($this->me()) as $a) {
            if ($this->rules->mayManage($this->me(), $a)) {
                $out[] = ['id' => $a->getId(), 'name' => $a->getName(), 'address' => $a->getAddress(), 'shared' => $a->isShared(), 'rules' => array_map(fn (MailRule $r) => $this->ruleJson($r), $this->rules->of($a))];
            }
        }

        return new JsonResponse($out);
    }

    #[Route('/{id}/rules', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function create(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        $b = $this->body($r);
        $rule = new MailRule($a);
        $error = $this->apply($rule, $b);
        if (null !== $error) {
            return $this->fail($error);
        }
        $rule->setPosition(\count($this->rules->of($a)));
        $this->em->persist($rule);
        $this->em->flush();
        // Ab jetzt gelten die Regeln für neue Mails; vorhandene nur auf Wunsch
        $moved = $this->after($a, $rule, $b);

        return new JsonResponse(['rule' => $this->ruleJson($rule), 'moved' => $moved]);
    }

    #[Route('/{id}/rules/{rid}', methods: ['PATCH'], requirements: ['id' => '\d+', 'rid' => '\d+'])]
    public function update(int $id, int $rid, Request $r): JsonResponse
    {
        $a = $this->account($id);
        $rule = $this->rule($a, $rid);
        $b = $this->body($r);
        if (isset($b['enabled'])) {
            $rule->setEnabled((bool) $b['enabled']);
        }
        if (isset($b['conditions']) || isset($b['target'])) {
            $error = $this->apply($rule, $b + ['conditions' => $rule->getConditions(), 'target' => $rule->getTarget(), 'markRead' => $rule->isMarkRead()]);
            if (null !== $error) {
                return $this->fail($error);
            }
        }
        $this->em->flush();
        $moved = $this->after($a, $rule, $b);

        return new JsonResponse(['rule' => $this->ruleJson($rule), 'moved' => $moved]);
    }

    #[Route('/{id}/rules/{rid}', methods: ['DELETE'], requirements: ['id' => '\d+', 'rid' => '\d+'])]
    public function delete(int $id, int $rid): JsonResponse
    {
        $a = $this->account($id);
        $this->em->remove($this->rule($a, $rid));
        $this->em->flush();

        return new JsonResponse(['ok' => true]);
    }

    /** Reihenfolge: die erste passende Regel gewinnt */
    #[Route('/{id}/rules/order', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function order(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        $ids = array_map('intval', (array) ($this->body($r)['ids'] ?? []));
        foreach ($this->rules->of($a) as $rule) {
            $pos = array_search($rule->getId(), $ids, true);
            $rule->setPosition(false === $pos ? 999 : (int) $pos);
        }
        $this->em->flush();

        return new JsonResponse(array_map(fn (MailRule $x) => $this->ruleJson($x), $this->rules->of($a)));
    }

    /** Wie viele Mails im Posteingang passen schon? */
    #[Route('/{id}/rules/preview', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function preview(int $id, Request $r): JsonResponse
    {
        $a = $this->account($id);
        $rule = new MailRule($a);
        $rule->setConditions((array) ($this->body($r)['conditions'] ?? []));
        try {
            $hits = $this->rules->matching($a, $rule);
        } catch (\Throwable) {
            return $this->fail('Der Posteingang ließ sich nicht prüfen.', 502);
        }

        return new JsonResponse(['count' => \count($hits), 'latest' => $hits[0]['subject'] ?? null]);
    }

    /** @param array<string, mixed> $b */
    private function apply(MailRule $rule, array $b): ?string
    {
        $rule->setConditions((array) ($b['conditions'] ?? []));
        if ([] === $rule->getConditions()) {
            return 'Gib mindestens eine Bedingung an.';
        }
        $target = trim((string) ($b['target'] ?? ''));
        if ('' === $target || 'INBOX' === $target) {
            return 'Wähle einen Ordner.';
        }
        $rule->setTarget(mb_substr($target, 0, 300));
        $rule->setMarkRead((bool) ($b['markRead'] ?? false));

        return null;
    }

    /** @param array<string, mixed> $b */
    private function after(MailAccount $a, MailRule $rule, array $b): int
    {
        try {
            $this->rules->run($a);

            return !empty($b['applyExisting']) && $rule->isEnabled() ? $this->rules->applyExisting($a, $rule) : 0;
        } catch (\Throwable) {
            return 0;
        }
    }

    /** @return array<string, mixed> */
    private function ruleJson(MailRule $r): array
    {
        return ['id' => $r->getId(), 'conditions' => $r->getConditions(), 'target' => $r->getTarget(), 'markRead' => $r->isMarkRead(), 'enabled' => $r->isEnabled(), 'hits' => $r->getHits(), 'lastHit' => $r->getLastHit()?->format(DATE_ATOM)];
    }

    private function account(int $id): MailAccount
    {
        $a = $this->em->find(MailAccount::class, $id);
        if (!$a instanceof MailAccount || !$this->mail->canUse($this->me(), $a)) {
            throw $this->createNotFoundException();
        }
        if (!$this->rules->mayManage($this->me(), $a)) {
            throw $this->createAccessDeniedException();
        }

        return $a;
    }

    private function rule(MailAccount $a, int $rid): MailRule
    {
        $r = $this->em->find(MailRule::class, $rid);
        if (!$r instanceof MailRule || $r->getAccount() !== $a) {
            throw $this->createNotFoundException();
        }

        return $r;
    }
}
