<?php

namespace Tests\Feature\Demo;

use App\Demo\DemoState;
use App\Demo\Timeline;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

// App\Demo\Timeline: epoch and offsets, days of Zurich across DST and leap days (level L1 of §11.2)
class TimelineTest extends TestCase
{
    use RefreshDatabase;

    public function testEpochCoversTheHistoryMonthsIncludingTheInstallMonth()
    {
        $timeline = Timeline::forInstall('2026-11-23', 35);

        $this->assertSame(['epoch' => '2024-01-01', 'as_of' => '2026-11-23'], $timeline->toArray());
        $this->assertSame(34, $timeline->monthIndex('2026-11-30'));
        $this->assertSame(0, $timeline->monthIndex('2024-01-31'));
    }

    public function testOffsetsFromEpochAndInstall()
    {
        $timeline = new Timeline('2024-01-01', '2026-11-23');

        $this->assertSame('2024-02-01', $timeline->monthsFromEpoch(1)->toDateString());
        $this->assertSame('2025-12-01', $timeline->monthsBeforeInstall(11)->toDateString());
        $this->assertSame('2026-11-01', $timeline->monthsBeforeInstall(0)->toDateString());
        $this->assertSame('2026-08-25', $timeline->daysBeforeInstall(90)->toDateString());
        // offsets never overflow into the next month
        $this->assertSame('2024-02-01', (new Timeline('2024-01-01', '2024-03-31'))->monthsBeforeInstall(1)->toDateString());
    }

    public function testForInstallDefaultsToYesterdayInZurich()
    {
        // 23:30 UTC on 1 January is already 2 January in Zurich: the last complete day is 1 January
        CarbonImmutable::setTestNow('2027-01-01 23:30:00');
        try {
            $timeline = Timeline::forInstall();
            $this->assertSame('2027-01-01', $timeline->asOf->toDateString());
            $this->assertSame('2024-03-01', $timeline->epoch->toDateString());
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function testDaysOfZurichAcrossDaylightSavingTime()
    {
        $this->assertSame('2027-03-28', Timeline::day(CarbonImmutable::parse('2027-03-27 23:30:00', 'UTC')));
        $this->assertSame('2027-07-14', Timeline::day(CarbonImmutable::parse('2027-07-14 21:59:00', 'UTC')));
        $this->assertSame('2027-07-15', Timeline::day(CarbonImmutable::parse('2027-07-14 22:00:00', 'UTC')));

        $hours = fn ($day) => Timeline::startOfDay($day)->diffInHours(Timeline::endOfDay($day));
        $this->assertEquals(23, $hours('2027-03-28'));
        $this->assertEquals(25, $hours('2027-10-31'));
        $this->assertEquals(24, $hours('2027-06-01'));
        $this->assertSame('2027-03-27 23:00:00', Timeline::startOfDay('2027-03-28')->toDateTimeString());
    }

    public function testEightYearsOfDaysWithLeapDays()
    {
        $days = Timeline::days('2027-01-01', '2034-12-31');

        $this->assertCount(2922, $days);
        $this->assertSame(count($days), count(array_unique($days)));
        $this->assertContains('2028-02-29', $days);
        $this->assertContains('2032-02-29', $days);
        $this->assertNotContains('2030-02-29', $days);
        // every day starts where the previous one ends, also on DST days
        foreach (array_slice($days, 1) as $i => $day) {
            $this->assertTrue(Timeline::endOfDay($days[$i])->equalTo(Timeline::startOfDay($day)), $day);
        }
    }

    public function testRetentionStartIsTheFirstDayOfAUtcMonth()
    {
        $start = Timeline::retentionStart(CarbonImmutable::parse('2029-12-15 10:00:00', 'UTC'), 36);
        $this->assertSame('2026-12-01 00:00:00', $start->toDateTimeString());
        $this->assertSame('UTC', $start->timezoneName);

        // 23:30 UTC on 30 June is already July in Zurich, still June for the analytics (UTC months)
        $start = Timeline::retentionStart(CarbonImmutable::parse('2030-06-30 23:30:00', 'UTC'), 36);
        $this->assertSame('2027-06-01 00:00:00', $start->toDateTimeString());
        $this->assertSame('2027-06-01 00:00:00', Timeline::retentionStart(CarbonImmutable::parse('2030-07-01 01:30:00', 'Europe/Zurich'), 36)->toDateTimeString());
    }

    public function testRecurringRules()
    {
        $this->assertSame('2027-08-02', Timeline::firstWeekdayOfMonth(2027, 8, 1)->toDateString());
        $this->assertSame('2026-08-03', Timeline::firstWeekdayOfMonth(2026, 8, 1)->toDateString());
        $this->assertSame('2028-02-06', Timeline::firstWeekdayOfMonth(2028, 2, 7)->toDateString());
    }

    public function testCurrentReadsTheInstallMarker()
    {
        $this->assertNull(Timeline::current());

        DemoState::put('install', ['status' => 'installed', 'epoch' => '2024-01-01', 'as_of' => '2026-11-23']);
        $this->assertSame(['epoch' => '2024-01-01', 'as_of' => '2026-11-23'], Timeline::current()->toArray());
    }

    public function testRejectsInvalidInput()
    {
        $this->expectException(InvalidArgumentException::class);
        new Timeline('2026-12-01', '2026-11-23');
    }

    public function testRejectsMalformedDates()
    {
        $this->expectException(InvalidArgumentException::class);
        Timeline::date('23/11/2026');
    }
}
