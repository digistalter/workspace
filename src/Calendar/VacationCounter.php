<?php

declare(strict_types=1);

namespace App\Calendar;

use App\Entity\Member;

/**
 * Zählt Urlaubstage: nur eigene Arbeitstage, die im Bundesland des Workspace kein Feiertag sind.
 * Halber erster oder letzter Tag zählt ½, aber nur, wenn dieser Tag überhaupt zählt. Ergebnis je Jahr.
 */
final class VacationCounter
{
    /** @return array<int, float> Jahr => Tage */
    public static function count(Member $m, \DateTimeImmutable $from, \DateTimeImmutable $to, string $state, bool $halfStart = false, bool $halfEnd = false): array
    {
        $out = [];
        $from = $from->setTime(0, 0);
        $to = $to->setTime(0, 0);
        for ($d = $from; $d <= $to; $d = $d->modify('+1 day')) {
            if (!self::counts($m, $d, $state)) {
                continue;
            }
            $v = 1.0;
            if (($halfStart && $d == $from) || ($halfEnd && $d == $to)) {
                $v = 0.5;
            }
            if ($halfStart && $halfEnd && $from == $to) {
                $v = 0.5;
            }
            $y = (int) $d->format('Y');
            $out[$y] = ($out[$y] ?? 0.0) + $v;
        }

        return $out;
    }

    public static function counts(Member $m, \DateTimeImmutable $d, string $state): bool
    {
        return \in_array(((int) $d->format('N')) - 1, $m->getWorkdays(), true) && !Holidays::isHoliday($d, $state);
    }
}
