<?php

namespace Tests\Unit\Promotions;

use App\Promotion;
use App\Promotions\PromotionSchedule;
use Carbon\CarbonImmutable;
use Tests\TestCase;

// The calendar of a promotion (§2.3 rule 1) in the time of Zurich: dates, weekdays, time windows across midnight,
// the days the clocks change; and the derived state of a promotion (§3).
class PromotionScheduleTest extends TestCase
{
    private function promo(array $values): Promotion
    {
        return (new Promotion)->forceFill($values + ['weekdays' => Promotion::EVERY_DAY, 'status' => Promotion::ACTIVE,
            'redemptions_count' => 0, 'discount_total' => 0]);
    }

    private function at(string $zurich): CarbonImmutable
    {
        return CarbonImmutable::parse($zurich, 'Europe/Zurich')->utc();
    }

    public function testDatesAreHalfOpen()
    {
        $p = $this->promo(['starts_at' => CarbonImmutable::parse('2026-12-10 08:00:00', 'UTC'), 'ends_at' => CarbonImmutable::parse('2026-12-20 08:00:00', 'UTC')]);

        $this->assertFalse(PromotionSchedule::matches($p, CarbonImmutable::parse('2026-12-10 07:59:59', 'UTC')));
        $this->assertTrue(PromotionSchedule::matches($p, CarbonImmutable::parse('2026-12-10 08:00:00', 'UTC')));
        $this->assertTrue(PromotionSchedule::matches($p, CarbonImmutable::parse('2026-12-20 07:59:59', 'UTC')));
        $this->assertFalse(PromotionSchedule::matches($p, CarbonImmutable::parse('2026-12-20 08:00:00', 'UTC')));
        $this->assertTrue(PromotionSchedule::matches($this->promo([]), CarbonImmutable::parse('2040-01-01', 'UTC')), 'open-ended');
    }

    public function testWeekdaysInTheTimeOfZurich()
    {
        // weekends only (bit 5 = Saturday, bit 6 = Sunday)
        $weekend = $this->promo(['weekdays' => 0b1100000]);

        $this->assertFalse(PromotionSchedule::matches($weekend, $this->at('2026-12-11 23:59')));
        // 23:30 UTC on Friday is already Saturday in Zurich
        $this->assertTrue(PromotionSchedule::matches($weekend, CarbonImmutable::parse('2026-12-11 23:30:00', 'UTC')));
        $this->assertTrue(PromotionSchedule::matches($weekend, $this->at('2026-12-13 23:59')));
        $this->assertFalse(PromotionSchedule::matches($weekend, $this->at('2026-12-14 00:00')));
    }

    public function testTimeWindowAcrossMidnightBelongsToTheDayItStarted()
    {
        // Friday night 22:00–02:00 (bit 4 = Friday)
        $night = $this->promo(['weekdays' => 0b0010000, 'time_from' => '22:00:00', 'time_to' => '02:00:00']);

        $this->assertFalse(PromotionSchedule::matches($night, $this->at('2026-12-11 21:59')));
        $this->assertTrue(PromotionSchedule::matches($night, $this->at('2026-12-11 22:00')));
        $this->assertTrue(PromotionSchedule::matches($night, $this->at('2026-12-12 01:59')), 'Saturday 01:59 is still Friday night');
        $this->assertFalse(PromotionSchedule::matches($night, $this->at('2026-12-12 02:00')));
        $this->assertFalse(PromotionSchedule::matches($night, $this->at('2026-12-12 22:30')), 'Saturday evening');
        $this->assertFalse(PromotionSchedule::matches($night, $this->at('2026-12-11 01:00')), 'Friday 01:00 belongs to Thursday night');
    }

    public function testTheDaysTheClocksChange()
    {
        $happy = $this->promo(['time_from' => '18:00', 'time_to' => '20:00']);
        // Sunday 28 March 2027 (23 hours) and Sunday 31 October 2027 (25 hours): the local clock decides
        foreach (['2027-03-28', '2027-10-31'] as $day) {
            $this->assertFalse(PromotionSchedule::matches($happy, $this->at("{$day} 17:59")), $day);
            $this->assertTrue(PromotionSchedule::matches($happy, $this->at("{$day} 18:00")), $day);
            $this->assertTrue(PromotionSchedule::matches($happy, $this->at("{$day} 19:59")), $day);
            $this->assertFalse(PromotionSchedule::matches($happy, $this->at("{$day} 20:00")), $day);
        }
        // 18:00 in Zurich is 17:00 UTC in winter and 16:00 UTC in summer
        $this->assertTrue(PromotionSchedule::matches($happy, CarbonImmutable::parse('2027-03-29 16:00:00', 'UTC')));
        $this->assertFalse(PromotionSchedule::matches($happy, CarbonImmutable::parse('2027-03-27 16:00:00', 'UTC')));

        // a night window over the change of time: 01:00–04:00 on 31 October 2027 lasts 4 real hours
        $late = $this->promo(['weekdays' => 0b0100000, 'time_from' => '23:00', 'time_to' => '04:00']);
        $this->assertTrue(PromotionSchedule::matches($late, CarbonImmutable::parse('2027-10-31 00:30:00', 'UTC')), '02:30 summer time');
        $this->assertTrue(PromotionSchedule::matches($late, CarbonImmutable::parse('2027-10-31 01:30:00', 'UTC')), '02:30 winter time');
        $this->assertFalse(PromotionSchedule::matches($late, CarbonImmutable::parse('2027-10-31 03:00:00', 'UTC')), '04:00 winter time');
    }

    public function testDerivedState()
    {
        $now = CarbonImmutable::parse('2026-12-07 12:00:00', 'UTC');

        $this->assertSame(Promotion::DRAFT, $this->promo(['status' => Promotion::DRAFT])->state($now));
        $this->assertSame(Promotion::PAUSED, $this->promo(['status' => Promotion::PAUSED, 'ends_at' => $now->subDay()])->state($now));
        $this->assertSame(Promotion::LIVE, $this->promo([])->state($now));
        $this->assertSame(Promotion::SCHEDULED, $this->promo(['starts_at' => $now->addHour()])->state($now));
        $this->assertSame(Promotion::EXPIRED, $this->promo(['ends_at' => $now])->state($now));
        $this->assertSame(Promotion::EXHAUSTED, $this->promo(['max_redemptions' => 3, 'redemptions_count' => 3])->state($now));
        $this->assertSame(Promotion::EXHAUSTED, $this->promo(['budget' => 50, 'discount_total' => 50])->state($now));
        // expired wins over exhausted: the campaign is over either way
        $this->assertSame(Promotion::EXPIRED, $this->promo(['ends_at' => $now->subDay(), 'max_redemptions' => 1, 'redemptions_count' => 1])->state($now));
    }
}
