<?php

declare(strict_types=1);

namespace App\Calendar;

use App\Entity\Event;
use App\Entity\Member;
use App\Entity\Workplace;
use App\Entity\WorkspaceSettings;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Geschichte von Homeoffice und Büro. Für die Zukunft zählen die festen Homeoffice-Tage plus Abweichungen;
 * abgelaufene Arbeitstage werden mit dem tatsächlichen Ort festgeschrieben, damit spätere Änderungen
 * an den festen Tagen die Vergangenheit nicht verändern.
 */
final class PresenceHistory
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    /** Erster Tag, der sich nachtragen lässt: 1. Januar des Vorjahres, frühestens ab Beginn der Geschichte */
    public function editableFrom(): \DateTimeImmutable
    {
        $since = $this->settings()?->getPresenceSince() ?? new \DateTimeImmutable('today');
        $jan = new \DateTimeImmutable('first day of january last year');

        return max($since, $jan->setTime(0, 0));
    }

    /** Schreibt alle abgelaufenen, noch offenen Arbeitstage fest (bis gestern). */
    public function fixPast(?\DateTimeImmutable $today = null): int
    {
        $ws = $this->settings();
        if (null === $ws) {
            return 0;
        }
        $today = ($today ?? new \DateTimeImmutable('today'))->setTime(0, 0);
        $from = $ws->getPresenceFixed()->modify('+1 day');
        if ($from >= $today) {
            return 0;
        }
        $members = $this->em->getRepository(Member::class)->findAll();
        $rows = [];
        foreach ($this->em->createQuery('SELECT w FROM '.Workplace::class.' w WHERE w.day >= :a AND w.day < :b')->setParameters(['a' => $from, 'b' => $today])->getResult() as $w) {
            /** @var Workplace $w */
            $rows[$w->getMember()->getId().'|'.$w->getDay()->format('Y-m-d')] = true;
        }
        $vac = $this->vacation($from, $today);
        $state = $ws->getHolidayState();
        $n = 0;
        for ($d = $from; $d < $today; $d = $d->modify('+1 day')) {
            if (Holidays::isHoliday($d, $state)) {
                continue;
            }
            $wd = ((int) $d->format('N')) - 1;
            foreach ($members as $m) {
                $k = $m->getId().'|'.$d->format('Y-m-d');
                if (isset($rows[$k]) || isset($vac[$k]) || !\in_array($wd, $m->getWorkdays(), true) || $m->getCreatedAt()->setTime(0, 0) > $d) {
                    continue;
                }
                $this->em->persist(new Workplace($m, $d, \in_array($wd, $m->getHomeofficeDays(), true) ? 'home' : 'office'));
                ++$n;
            }
        }
        $ws->setPresenceFixed($today->modify('-1 day'));
        $this->em->flush();

        return $n;
    }

    /** Homeoffice-Tage im laufenden Jahr bis heute */
    public function homeDaysThisYear(Member $me): int
    {
        $this->fixPast();
        $today = new \DateTimeImmutable('today');
        $jan = $today->modify('first day of january this year');
        $n = (int) $this->em->createQuery('SELECT COUNT(w.id) FROM '.Workplace::class.' w WHERE w.member = :m AND w.place = :p AND w.day >= :a AND w.day < :b')
            ->setParameters(['m' => $me, 'p' => 'home', 'a' => $jan, 'b' => $today])->getSingleScalarResult();
        $wd = ((int) $today->format('N')) - 1;
        $row = $this->em->getRepository(Workplace::class)->findOneBy(['member' => $me, 'day' => $today]);
        $place = $row?->getPlace() ?? (\in_array($wd, $me->getHomeofficeDays(), true) ? 'home' : 'office');
        $free = Holidays::isHoliday($today, $this->settings()?->getHolidayState() ?? '') || !\in_array($wd, $me->getWorkdays(), true) || isset($this->vacation($today, $today->modify('+1 day'))[$me->getId().'|'.$today->format('Y-m-d')]);

        return $n + ('home' === $place && !$free ? 1 : 0);
    }

    /** Homeoffice-Tage im Vorjahr; vor Beginn der Geschichte nur, was nachgetragen wurde */
    public function homeDaysLastYear(Member $me): int
    {
        $jan = new \DateTimeImmutable('first day of january this year');

        return (int) $this->em->createQuery('SELECT COUNT(w.id) FROM '.Workplace::class.' w WHERE w.member = :m AND w.place = :p AND w.day >= :a AND w.day < :b')
            ->setParameters(['m' => $me, 'p' => 'home', 'a' => $jan->modify('-1 year'), 'b' => $jan])->getSingleScalarResult();
    }

    /** Ob die Homeoffice-Geschichte das ganze Vorjahr umfasst */
    public function coversLastYear(): bool
    {
        return ($this->settings()?->getPresenceSince() ?? new \DateTimeImmutable('today')) <= new \DateTimeImmutable('first day of january last year');
    }

    /** @return array<string, true> „Person|Tag“ mit Urlaub */
    public function vacation(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $vac = [];
        foreach ($this->em->createQuery('SELECT e FROM '.Event::class.' e WHERE e.kind = \'vac\' AND e.startsAt < :b AND e.endsAt >= :a')->setParameters(['a' => $from, 'b' => $to])->getResult() as $e) {
            /** @var Event $e */
            for ($d = $e->getStartsAt()->setTime(0, 0); $d <= $e->getEndsAt(); $d = $d->modify('+1 day')) {
                $vac[$e->getOwner()->getId().'|'.$d->format('Y-m-d')] = true;
            }
        }

        return $vac;
    }

    private function settings(): ?WorkspaceSettings
    {
        return $this->em->find(WorkspaceSettings::class, 1);
    }
}
