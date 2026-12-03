<?php

namespace App\Promotions;

use App\Promotion;
use App\Restaurant;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The calendar of a promotion (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §2.3, rule 1), evaluated on the
 * moment the order is served (served_at, OpeningSchedule::servedAt), the one rule for menu, bag, order and demo:
 *   starts_at <= at < ends_at (UTC, null = open-ended),
 *   the day of Zurich in the weekdays mask (bit 0 = Monday … bit 6 = Sunday, as opening_hours.weekday),
 *   the time of Zurich in [time_from, time_to); time_to <= time_from = across midnight, and the hours after midnight
 *   belong to the day the window started (as a service of opening_hours that ends after midnight).
 * Both times null = all day.
 */
final class PromotionSchedule
{
    public static function matches(Promotion $promotion, CarbonInterface $at): bool
    {
        return self::inDates($promotion, $at) && self::inWeek($promotion, $at);
    }

    /** inside starts_at … ends_at */
    public static function inDates(Promotion $promotion, CarbonInterface $at): bool
    {
        $at = CarbonImmutable::instance($at)->utc();

        return ($promotion->starts_at === null || $promotion->starts_at <= $at)
            && ($promotion->ends_at === null || $at < $promotion->ends_at);
    }

    /** the day of the week and the time window, in the time of Zurich */
    public static function inWeek(Promotion $promotion, CarbonInterface $at): bool
    {
        $local = CarbonImmutable::instance($at)->setTimezone(Restaurant::TIMEZONE);
        $mask = $promotion->weekdays ?? Promotion::EVERY_DAY;
        $from = $promotion->time_from;
        $to = $promotion->time_to;
        if ($from === null || $to === null) {
            return self::dayIn($mask, $local);
        }
        $time = $local->format('H:i:s');
        $from = self::seconds($from);
        $to = self::seconds($to);
        if ($from < $to) {
            return self::dayIn($mask, $local) && $from <= $time && $time < $to;
        }

        // across midnight: the evening counts for today, the small hours for the day before
        return ($time >= $from && self::dayIn($mask, $local))
            || ($time < $to && self::dayIn($mask, $local->subDay()));
    }

    /** "18:00" or "18:00:00" → "18:00:00" (comparable as strings) */
    private static function seconds(string $time): string
    {
        return strlen($time) === 5 ? $time.':00' : $time;
    }

    private static function dayIn(int $mask, CarbonImmutable $local): bool
    {
        return ($mask & (1 << ($local->dayOfWeekIso - 1))) !== 0;
    }
}
