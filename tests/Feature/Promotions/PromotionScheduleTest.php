<?php

namespace Tests\Feature\Promotions;

use App\Promotion;
use App\Promotions\PromotionSchedule;
use Carbon\CarbonImmutable;
use Tests\TestCase;

// The calendar of a promotion (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §2.3), on the clock of Zurich. No database.
class PromotionScheduleTest extends TestCase
{
    private function promo(array $attrs): Promotion
    {
        return (new Promotion)->forceFill($attrs + ['status' => Promotion::ACTIVE, 'weekdays' => Promotion::EVERY_DAY]);
    }

    // a moment given on the Zurich clock
    private function zurich(string $local): CarbonImmutable
    {
        return CarbonImmutable::parse($local, 'Europe/Zurich')->utc();
    }

    public function testWithoutLimitsItIsAlwaysWithin()
    {
        $this->assertTrue(PromotionSchedule::isWithin($this->promo([]), $this->zurich('2030-03-04 03:00')));
    }

    public function testTheDatesAreAnInstantRangeStartIncludedEndExcluded()
    {
        $p = $this->promo(['starts_at' => '2026-12-20 10:00:00', 'ends_at' => '2026-12-21 10:00:00']);

        $this->assertFalse(PromotionSchedule::isWithin($p, CarbonImmutable::parse('2026-12-20 09:59:59', 'UTC')));
        $this->assertTrue(PromotionSchedule::isWithin($p, CarbonImmutable::parse('2026-12-20 10:00:00', 'UTC')));
        $this->assertFalse(PromotionSchedule::isWithin($p, CarbonImmutable::parse('2026-12-21 10:00:00', 'UTC')));
    }

    public function testTheWeekdayMaskStartsOnMondayAndIsReadInZurich()
    {
        // Saturday and Sunday: bits 5 and 6
        $weekend = $this->promo(['weekdays' => (1 << 5) | (1 << 6)]);

        $this->assertTrue(PromotionSchedule::isWithin($weekend, $this->zurich('2026-12-19 12:00')), 'a Saturday');
        $this->assertTrue(PromotionSchedule::isWithin($weekend, $this->zurich('2026-12-20 12:00')), 'a Sunday');
        $this->assertFalse(PromotionSchedule::isWithin($weekend, $this->zurich('2026-12-21 12:00')), 'a Monday');
        // 00:30 Zurich of a Saturday is still Friday 23:30 in UTC: the clock of Zurich decides
        $this->assertTrue(PromotionSchedule::isWithin($weekend, CarbonImmutable::parse('2026-12-18 23:30:00', 'UTC')));
        // Friday midnight to Saturday: 23:30 UTC on Saturday is already Sunday in Zurich
        $this->assertTrue(PromotionSchedule::isWithin($this->promo(['weekdays' => 1 << 6]), CarbonImmutable::parse('2026-12-19 23:30:00', 'UTC')));
    }

    public function testATimeSlotIsStartIncludedEndExcluded()
    {
        $happyHour = $this->promo(['time_from' => '18:00:00', 'time_to' => '20:00:00']);

        $this->assertFalse(PromotionSchedule::isWithin($happyHour, $this->zurich('2026-12-18 17:59:59')));
        $this->assertTrue(PromotionSchedule::isWithin($happyHour, $this->zurich('2026-12-18 18:00:00')));
        $this->assertTrue(PromotionSchedule::isWithin($happyHour, $this->zurich('2026-12-18 19:59:59')));
        $this->assertFalse(PromotionSchedule::isWithin($happyHour, $this->zurich('2026-12-18 20:00:00')));
    }

    public function testASlotAcrossMidnightBelongsToTheDayItStartedOn()
    {
        // Friday only, 22:00-02:00
        $night = $this->promo(['weekdays' => 1 << 4, 'time_from' => '22:00:00', 'time_to' => '02:00:00']);

        $this->assertTrue(PromotionSchedule::isWithin($night, $this->zurich('2026-12-18 23:00')), 'Friday evening');
        $this->assertTrue(PromotionSchedule::isWithin($night, $this->zurich('2026-12-19 01:00')), 'Saturday small hours, started on Friday');
        $this->assertFalse(PromotionSchedule::isWithin($night, $this->zurich('2026-12-19 02:00')), 'the end is excluded');
        $this->assertFalse(PromotionSchedule::isWithin($night, $this->zurich('2026-12-19 23:00')), 'Saturday evening, not Friday');
        $this->assertFalse(PromotionSchedule::isWithin($night, $this->zurich('2026-12-18 01:00')), 'Friday small hours belong to Thursday');
    }

    public function testTheClockOfZurichFollowsSummerTime()
    {
        $lunch = $this->promo(['time_from' => '12:00:00', 'time_to' => '14:00:00']);

        $this->assertTrue(PromotionSchedule::isWithin($lunch, CarbonImmutable::parse('2027-07-01 10:30:00', 'UTC')), '12:30 in summer (UTC+2)');
        $this->assertFalse(PromotionSchedule::isWithin($lunch, CarbonImmutable::parse('2027-12-01 10:30:00', 'UTC')), '11:30 in winter (UTC+1)');
    }

    public function testTheStateIsDerivedFromTheDatesTheLimitsAndTheSavedStatus()
    {
        $now = CarbonImmutable::parse('2026-12-18 12:00:00', 'UTC');
        $live = $this->promo(['starts_at' => '2026-12-01 00:00:00', 'ends_at' => '2027-01-01 00:00:00', 'redemptions_count' => 0, 'discount_total' => 0]);

        $this->assertSame('live', $live->state($now));
        $this->assertSame('scheduled', $this->promo(['starts_at' => '2026-12-19 00:00:00'])->state($now));
        $this->assertSame('expired', $this->promo(['ends_at' => '2026-12-18 12:00:00'])->state($now));
        $this->assertSame('exhausted', $this->promo(['max_redemptions' => 5, 'redemptions_count' => 5])->state($now));
        $this->assertSame('exhausted', $this->promo(['budget' => 50, 'discount_total' => 50])->state($now));
        $this->assertSame('paused', $this->promo(['status' => Promotion::PAUSED])->state($now));
        $this->assertSame('draft', $this->promo(['status' => Promotion::DRAFT])->state($now));
    }
}
