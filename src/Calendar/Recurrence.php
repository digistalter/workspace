<?php

declare(strict_types=1);

namespace App\Calendar;

use App\Entity\Event;

/** Löst Serien in einzelne Vorkommen auf (täglich, wöchentlich, alle 2 Wochen, monatlich, jährlich). */
final class Recurrence
{
    private const MAX = 1000;

    /** @return list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}> Beginn und Ende je Vorkommen im Zeitraum */
    public static function occurrences(Event $e, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $s = $e->getStartsAt();
        $len = $e->getEndsAt()->getTimestamp() - $s->getTimestamp();
        $step = match ($e->getRepeat()) {
            'daily' => '+1 day', 'weekly' => '+1 week', 'biweekly' => '+2 weeks', 'monthly' => '+1 month', 'yearly' => '+1 year', default => null,
        };
        $endOf = static fn (\DateTimeImmutable $x) => $x->modify('+'.$len.' seconds');
        $overlaps = static fn (\DateTimeImmutable $a, \DateTimeImmutable $b) => $a < $to && ($b > $from || ($b == $a && $a >= $from));
        if (null === $step) {
            return $overlaps($s, $e->getEndsAt()) ? [[$s, $e->getEndsAt()]] : [];
        }
        $until = $e->getRepeatUntil()?->setTime(23, 59, 59);
        $out = [];
        // Monatlich am 31.: Monate ohne diesen Tag werden übersprungen (wie in Kalender-Apps üblich)
        // Bei festen Abständen direkt kurz vor den Zeitraum springen
        $days = ['daily' => 1, 'weekly' => 7, 'biweekly' => 14][$e->getRepeat()] ?? null;
        $i0 = 0;
        if (null !== $days && $from > $s) {
            $i0 = max(0, intdiv((int) (($from->getTimestamp() - $len - $s->getTimestamp()) / 86400), $days) - 1);
        }
        for ($i = $i0, $n = 0; $n < self::MAX; ++$i) {
            $occ = 0 === $i ? $s : self::nth($s, $e->getRepeat(), $i);
            if (null === $occ) {
                continue;
            }
            ++$n;
            if ($occ >= $to || (null !== $until && $occ > $until)) {
                break;
            }
            if (\in_array($occ->format('Y-m-d'), $e->getExdates(), true)) {
                continue;
            }
            $end = $endOf($occ);
            if ($overlaps($occ, $end)) {
                $out[] = [$occ, $end];
            }
        }

        return $out;
    }

    private static function nth(\DateTimeImmutable $s, string $repeat, int $i): ?\DateTimeImmutable
    {
        return match ($repeat) {
            'daily' => $s->modify("+$i day"),
            'weekly' => $s->modify("+$i week"),
            'biweekly' => $s->modify('+'.(2 * $i).' week'),
            'monthly', 'yearly' => self::sameDay($s, 'monthly' === $repeat ? $i : 12 * $i),
            default => null,
        };
    }

    private static function sameDay(\DateTimeImmutable $s, int $months): ?\DateTimeImmutable
    {
        $y = (int) $s->format('Y');
        $m = (int) $s->format('n') + $months;
        $y += intdiv($m - 1, 12);
        $m = ($m - 1) % 12 + 1;
        $d = (int) $s->format('j');
        if (!checkdate($m, $d, $y)) {
            return null;
        }

        return $s->setDate($y, $m, $d);
    }
}
