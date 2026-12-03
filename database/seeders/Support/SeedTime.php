<?php

namespace Database\Seeders\Support;

use App\Demo\Timeline;
use Carbon\CarbonImmutable;

// Dates of the seeders, always relative to the install day (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §9.2):
// the timeline saved in demo_state on an installed demo, otherwise an install made on
// config('seeding.as_of') (SEED_AS_OF, default yesterday: the last complete day). phpunit.xml fixes SEED_AS_OF so the suite does
// not change from one day to the next. No seeder writes an absolute date.
final class SeedTime
{
    public static function timeline(): Timeline
    {
        return Timeline::current() ?? Timeline::forInstall(config('seeding.as_of') ?: null);
    }

    /** the install day (YYYY-MM-DD, Zurich) */
    public static function asOf(): string
    {
        return self::timeline()->asOf->toDateString();
    }

    /** first day of the month n months before the install month */
    public static function monthsBefore(int $n): string
    {
        return self::timeline()->monthsBeforeInstall($n)->toDateString();
    }

    /** last day of the month n months before the install month */
    public static function endOfMonthBefore(int $n): string
    {
        return self::timeline()->monthsBeforeInstall($n)->endOfMonth()->toDateString();
    }

    public static function daysBefore(int $n): string
    {
        return self::timeline()->daysBeforeInstall($n)->toDateString();
    }

    /** the last moment of the install day, in UTC: generated rows never go beyond it */
    public static function endOfInstallDay(): CarbonImmutable
    {
        return Timeline::endOfDay(self::asOf())->subSecond();
    }
}
