<?php

namespace Tests\Unit;

use App\Demo\Timeline;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

// Level L1 of the time strategy (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §11.2): the calendar of the demo data on
// every one of the 2,922 days of 8 years (2027–2034, leap days 2028 and 2032) and on every hour of the days the
// clocks change, without a database. Days are days of Zurich, retention months are UTC months.
class DemoCalendarTest extends TestCase
{
    public function testEveryDayOfEightYears()
    {
        $days = Timeline::days('2027-01-01', '2034-12-31');
        $this->assertCount(2922, $days);
        $this->assertContains('2028-02-29', $days);
        $this->assertContains('2032-02-29', $days);

        $short = [];
        $long = [];
        foreach ($days as $i => $day) {
            $start = Timeline::startOfDay($day);
            $end = Timeline::endOfDay($day);
            $hours = $start->diffInHours($end);
            // a day ends where the next one starts, with no gap and no overlap
            if (isset($days[$i + 1])) {
                $this->assertTrue($end->equalTo(Timeline::startOfDay($days[$i + 1])), $day);
            }
            // the first and the last minute of the day belong to it
            $this->assertSame($day, Timeline::day($start), $day);
            $this->assertSame($day, Timeline::day($end->subMinute()), $day);
            match ($hours) {
                23.0 => $short[] = $day,
                25.0 => $long[] = $day,
                24.0 => null,
                default => $this->fail("{$day} lasts {$hours} hours"),
            };
        }

        // the last Sunday of March and of October of every year
        $this->assertSame(['2027-03-28', '2028-03-26', '2029-03-25', '2030-03-31', '2031-03-30', '2032-03-28', '2033-03-27', '2034-03-26'], $short);
        $this->assertSame(['2027-10-31', '2028-10-29', '2029-10-28', '2030-10-27', '2031-10-26', '2032-10-31', '2033-10-30', '2034-10-29'], $long);
    }

    public function testEveryHourOfTheDaysTheClocksChange()
    {
        foreach (['2027-03-28' => 23, '2027-10-31' => 25, '2032-03-28' => 23, '2032-10-31' => 25] as $day => $hours) {
            $moment = Timeline::startOfDay($day);
            for ($h = 0; $h < $hours; $h++, $moment = $moment->addHour()) {
                $this->assertSame($day, Timeline::day($moment), "{$day} +{$h} h");
            }
            $this->assertNotSame($day, Timeline::day($moment), "{$day} ends after {$hours} hours");
        }
    }

    public function testTheRetentionMovesOneWholeMonthAtATime()
    {
        $previous = null;
        foreach (Timeline::days('2027-01-01', '2034-12-31') as $day) {
            foreach (['00:00:00', '23:59:59'] as $time) {
                $start = Timeline::retentionStart(CarbonImmutable::parse("{$day} {$time}", 'UTC'), 36);
                $this->assertSame(1, $start->day);
                $this->assertSame('00:00:00', $start->format('H:i:s'));
                $this->assertSame(36, (int) $start->diffInMonths(CarbonImmutable::parse($day, 'UTC')->startOfMonth()), $day);
                if ($previous !== null) {
                    $this->assertContains((int) $previous->diffInMonths($start), [0, 1], $day);
                }
                $previous = $start;
            }
        }
    }
}
