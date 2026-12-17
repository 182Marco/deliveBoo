<?php

namespace App\Promotions;

use App\Promotion;
use App\Restaurant;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The calendar of a promotion (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §2.3): the one rule that says whether a
 * promotion applies at a given moment. Dates are UTC instants; weekdays (bit 0 = Monday) and the time slot are read on the
 * clock of Zurich (Restaurant::TIMEZONE), like opening_hours. A slot with time_to <= time_from crosses midnight and the
 * hours after midnight belong to the day it started on. The moment is the departure of the order (OpeningSchedule::servedAt).
 */
final class PromotionSchedule
{
    public static function isWithin(Promotion $promotion, CarbonInterface $at): bool
    {
        $at = CarbonImmutable::instance($at);
        if ($promotion->starts_at && $at < $promotion->starts_at) {
            return false;
        }
        if ($promotion->ends_at && $at >= $promotion->ends_at) {
            return false;
        }

        $local = $at->setTimezone(Restaurant::TIMEZONE);
        $day = $local->dayOfWeekIso - 1;
        $mask = (int) ($promotion->weekdays ?? Promotion::EVERY_DAY);
        if ($promotion->time_from === null || $promotion->time_to === null) {
            return self::onDay($mask, $day);
        }

        $from = self::seconds($promotion->time_from);
        $to = self::seconds($promotion->time_to);
        $now = $local->secondsSinceMidnight();
        if ($to > $from) {
            return $now >= $from && $now < $to && self::onDay($mask, $day);
        }
        // crosses midnight: the evening is on its own day, the small hours on the day before
        if ($now >= $from) {
            return self::onDay($mask, $day);
        }

        return $now < $to && self::onDay($mask, ($day + 6) % 7);
    }

    private static function onDay(int $mask, int $day): bool
    {
        return ($mask & (1 << $day)) !== 0;
    }

    // "HH:MM" or "HH:MM:SS" (the time column) to seconds since midnight
    private static function seconds(string $time): int
    {
        [$h, $m, $s] = array_map('intval', array_pad(explode(':', $time), 3, 0));

        return $h * 3600 + $m * 60 + $s;
    }
}
