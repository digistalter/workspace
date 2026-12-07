<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Calendar\Holidays;
use App\Calendar\Recurrence;
use App\Calendar\VacationCounter;
use App\Entity\Event;
use App\Entity\Member;
use PHPUnit\Framework\TestCase;

final class CalendarRulesTest extends TestCase
{
    public function testEasterAndMovableHolidays(): void
    {
        self::assertSame('2026-04-05', Holidays::easter(2026)->format('Y-m-d'));
        self::assertSame('2027-03-28', Holidays::easter(2027)->format('Y-m-d'));
        $nrw = Holidays::forYear(2026, 'Nordrhein-Westfalen');
        self::assertSame('Karfreitag', $nrw['2026-04-03']);
        self::assertSame('Fronleichnam', $nrw['2026-06-04']);
        self::assertSame('Allerheiligen', $nrw['2026-11-01']);
        self::assertArrayNotHasKey('2026-11-18', $nrw);
        self::assertSame('Buß- und Bettag', Holidays::forYear(2026, 'Sachsen')['2026-11-18']);
        self::assertArrayNotHasKey('2026-06-04', Holidays::forYear(2026, ''));
    }

    public function testVacationCountsOnlyWorkdaysWithoutHolidays(): void
    {
        $anna = new Member('Anna', 'anna', '#000000');
        $ben = new Member('Ben', 'ben', '#000000');
        $ben->setWorkdays([0, 1, 3, 4, 5]); // arbeitet samstags, mittwochs frei
        $d = static fn (string $s) => new \DateTimeImmutable($s);
        // 21.–31.12.2026, Mo–Fr: 25.12. ist Feiertag → 8 Tage
        self::assertSame([2026 => 8.0], VacationCounter::count($anna, $d('2026-12-21'), $d('2026-12-31'), 'Nordrhein-Westfalen'));
        // Über den Jahreswechsel: je Jahr
        self::assertSame([2026 => 8.0, 2027 => 5.0], VacationCounter::count($anna, $d('2026-12-21'), $d('2027-01-08'), 'Nordrhein-Westfalen'));
        // Ben: 21.–27.12.2026, 26.12. ist ein Samstag und Feiertag → 3 Tage
        self::assertSame([2026 => 3.0], VacationCounter::count($ben, $d('2026-12-21'), $d('2026-12-27'), 'Nordrhein-Westfalen'));
        // Halber erster und letzter Tag
        self::assertSame([2026 => 7.0], VacationCounter::count($anna, $d('2026-12-21'), $d('2026-12-31'), 'Nordrhein-Westfalen', true, true));
        // Halber Tag am Wochenende zählt nicht
        self::assertSame([2026 => 5.0], VacationCounter::count($anna, $d('2026-11-23'), $d('2026-11-28'), 'Nordrhein-Westfalen', false, true));
    }

    public function testRecurrence(): void
    {
        $m = new Member('Anna', 'anna', '#000000');
        $e = new Event($m, 'event', 'Jour fixe', new \DateTimeImmutable('2026-01-07 10:00'), new \DateTimeImmutable('2026-01-07 11:00'), false);
        $e->setRepeat('weekly');
        $occ = Recurrence::occurrences($e, new \DateTimeImmutable('2026-11-23'), new \DateTimeImmutable('2026-11-30'));
        self::assertCount(1, $occ);
        self::assertSame('2026-11-25 10:00', $occ[0][0]->format('Y-m-d H:i'));
        $e->addExdate('2026-11-25');
        self::assertCount(0, Recurrence::occurrences($e, new \DateTimeImmutable('2026-11-23'), new \DateTimeImmutable('2026-11-30')));
        $e->setRepeatUntil(new \DateTimeImmutable('2026-06-30'));
        self::assertCount(0, Recurrence::occurrences($e, new \DateTimeImmutable('2026-07-01'), new \DateTimeImmutable('2026-12-31')));
        $b = new Event($m, 'event', 'Monatsende', new \DateTimeImmutable('2026-01-31 09:00'), new \DateTimeImmutable('2026-01-31 10:00'), false);
        $b->setRepeat('monthly');
        $dates = array_map(static fn ($o) => $o[0]->format('m-d'), Recurrence::occurrences($b, new \DateTimeImmutable('2026-01-01'), new \DateTimeImmutable('2026-06-01')));
        self::assertSame(['01-31', '03-31', '05-31'], $dates);
    }
}
