<?php

declare(strict_types=1);

namespace App\Mail;

use App\Entity\MailAccount;
use App\Entity\MailRule;
use App\Entity\Member;
use Doctrine\ORM\EntityManagerInterface;

/** Regeln ausführen: neue Mails im Posteingang prüfen und einsortieren. Die erste passende Regel gewinnt. */
final class MailRules
{
    /** Höchstens so viele Mails im Posteingang prüfen, wenn Regeln auf Vorhandenes angewendet werden */
    public const SCAN = 500;

    public function __construct(private readonly EntityManagerInterface $em, private readonly MailService $mail) {}

    /** @return list<MailRule> */
    public function of(MailAccount $a): array
    {
        return $this->em->getRepository(MailRule::class)->findBy(['account' => $a], ['position' => 'ASC', 'id' => 'ASC']);
    }

    /** Eigene Postfächer verwaltet die Person selbst, gemeinsame nur der Admin. Gilt auch für Ordner. */
    public function mayManage(Member $m, MailAccount $a): bool
    {
        return $this->mail->canUse($m, $a) && (!$a->isShared() || Member::ROLE_ADMIN === $m->getRole());
    }

    /** Neue Mails seit dem letzten Lauf; liefert die Zahl der verschobenen Mails */
    public function run(MailAccount $a, ?\DateTimeImmutable $now = null): int
    {
        $rules = array_values(array_filter($this->of($a), static fn (MailRule $r) => $r->isEnabled()));
        $g = $this->mail->gateway($a);
        if ([] === $rules) {
            // Ohne Regeln nichts nachholen: eine neue Regel gilt ab dem Anlegen
            if (null !== $a->getRulesUid()) {
                $a->setRulesUid(null);
                $this->em->flush();
            }

            return 0;
        }
        $since = $a->getRulesUid();
        $res = $g->inboxSince($a, $since);
        $a->setRulesUid($res['max']);
        $n = null === $since ? 0 : $this->apply($a, $rules, $res['items'], $now ?? new \DateTimeImmutable());
        $this->em->flush();

        return $n;
    }

    /**
     * Passende Mails im Posteingang (neueste zuerst).
     *
     * @return list<array<string, mixed>>
     */
    public function matching(MailAccount $a, MailRule $r): array
    {
        $items = $this->mail->gateway($a)->list($a, 'INBOX', 1, self::SCAN, 'all', '')['items'];

        return array_values(array_filter($items, static fn ($m) => $r->matches($m)));
    }

    /** Eine Regel auf die Mails anwenden, die schon im Posteingang liegen */
    public function applyExisting(MailAccount $a, MailRule $r): int
    {
        $n = $this->apply($a, [$r], $this->matching($a, $r), new \DateTimeImmutable());
        $this->em->flush();

        return $n;
    }

    /**
     * @param list<MailRule>             $rules
     * @param list<array<string, mixed>> $items
     */
    private function apply(MailAccount $a, array $rules, array $items, \DateTimeImmutable $now): int
    {
        $byRule = [];
        foreach ($items as $m) {
            foreach ($rules as $i => $r) {
                if ($r->matches($m)) {
                    $byRule[$i][] = (int) $m['uid'];
                    break;
                }
            }
        }
        $g = $this->mail->gateway($a);
        $n = 0;
        foreach ($byRule as $i => $uids) {
            $r = $rules[$i];
            try {
                if ($r->isMarkRead()) {
                    $g->setSeen($a, 'INBOX', $uids, true);
                }
                $g->move($a, 'INBOX', $uids, $r->getTarget());
                $r->hit(\count($uids), $now);
                $n += \count($uids);
            } catch (\Throwable) {
                // Ordner fehlt oder Anbieter nicht erreichbar: die Mails bleiben im Posteingang
            }
        }

        return $n;
    }

    /** Ordner umbenannt: Regeln zeigen auf den neuen Namen */
    public function folderRenamed(MailAccount $a, string $path, string $newPath): void
    {
        foreach ($this->of($a) as $r) {
            $t = $r->getTarget();
            if ($t === $path) {
                $r->setTarget($newPath);
            } elseif (str_starts_with($t, $path.'/') || str_starts_with($t, $path.'.')) {
                $r->setTarget($newPath.substr($t, \strlen($path)));
            }
        }
    }

    /** Ordner gelöscht: Regeln dorthin entfallen */
    public function folderDeleted(MailAccount $a, string $path): void
    {
        foreach ($this->of($a) as $r) {
            $t = $r->getTarget();
            if ($t === $path || str_starts_with($t, $path.'/') || str_starts_with($t, $path.'.')) {
                $this->em->remove($r);
            }
        }
    }
}
