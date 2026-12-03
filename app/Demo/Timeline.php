<?php

namespace App\Demo;

use App\Restaurant;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

// The single time reference of the demo data (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §9.2). The seeders and the
// generators never write absolute dates: they ask for offsets from the epoch or from the install date.
// Days are always days of Zurich (Restaurant::TIMEZONE); the database stays in UTC.
//   epoch = first day of the first of history_months months (install month included), written once, never changed
//   asOf  = the install day (foodsy:demo:install --as-of reproduces an install made on that day)
final class Timeline
{
    public const TIMEZONE = Restaurant::TIMEZONE;

    public readonly CarbonImmutable $epoch;

    public readonly CarbonImmutable $asOf;

    public function __construct(CarbonInterface|string $epoch, CarbonInterface|string $asOf)
    {
        $this->epoch = self::date($epoch);
        $this->asOf = self::date($asOf);
        if ($this->epoch->greaterThan($this->asOf)) {
            throw new InvalidArgumentException('The epoch must not be after the install day.');
        }
    }

    /**
     * The timeline of an install whose history ends on $asOf. Default: YESTERDAY in Zurich, the last complete
     * day: the seeders fill the whole as-of day, so today would put orders after the install moment ("in the
     * future"); the generator of the live days (Continuation) writes today up to now instead.
     */
    public static function forInstall(CarbonInterface|string|null $asOf = null, ?int $historyMonths = null): self
    {
        $asOf = self::date($asOf ?? CarbonImmutable::now()->setTimezone(self::TIMEZONE)->subDay());
        $months = $historyMonths ?? (int) config('demo_data.history_months');

        // the history covers $months whole months, the install month included
        return new self($asOf->startOfMonth()->subMonthsNoOverflow(max(0, $months - 1)), $asOf);
    }

    /** the timeline saved by install/adopt, null on a database that is not a demo */
    public static function current(): ?self
    {
        $install = DemoState::install();
        if (! isset($install['epoch'], $install['as_of'])) {
            return null;
        }

        return new self($install['epoch'], $install['as_of']);
    }

    /** first day of the k-th month after the epoch (k = 0: the epoch month) */
    public function monthsFromEpoch(int $k): CarbonImmutable
    {
        return $this->epoch->addMonthsNoOverflow($k);
    }

    /** first day of the month n months before the install month (n = 0: the install month) */
    public function monthsBeforeInstall(int $n): CarbonImmutable
    {
        return $this->asOf->startOfMonth()->subMonthsNoOverflow($n);
    }

    /** the day n days before the install day */
    public function daysBeforeInstall(int $n): CarbonImmutable
    {
        return $this->asOf->subDays($n);
    }

    /** whole months from the epoch to the month of $day (0 in the epoch month) */
    public function monthIndex(CarbonInterface|string $day): int
    {
        $day = self::date($day);

        return ($day->year - $this->epoch->year) * 12 + $day->month - $this->epoch->month;
    }

    public function toArray(): array
    {
        return ['epoch' => $this->epoch->toDateString(), 'as_of' => $this->asOf->toDateString()];
    }

    /** a day of Zurich at midnight (Zurich time zone), from a date string or from a moment */
    public static function date(CarbonInterface|string $value): CarbonImmutable
    {
        if (is_string($value)) {
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                throw new InvalidArgumentException("Expected a date YYYY-MM-DD, got \"$value\".");
            }

            return CarbonImmutable::createFromFormat('!Y-m-d', $value, self::TIMEZONE);
        }

        return CarbonImmutable::instance($value)->setTimezone(self::TIMEZONE)->startOfDay();
    }

    /** the day of Zurich (YYYY-MM-DD) a moment belongs to */
    public static function day(CarbonInterface $moment): string
    {
        return CarbonImmutable::instance($moment)->setTimezone(self::TIMEZONE)->toDateString();
    }

    /** the UTC moment a day of Zurich starts */
    public static function startOfDay(CarbonInterface|string $day): CarbonImmutable
    {
        return self::date($day)->utc();
    }

    /** the UTC moment a day of Zurich ends (= the start of the next one): 23 or 25 hours on DST days */
    public static function endOfDay(CarbonInterface|string $day): CarbonImmutable
    {
        return self::date($day)->addDay()->utc();
    }

    /** every day of Zurich from $from to $to, both included */
    public static function days(CarbonInterface|string $from, CarbonInterface|string $to): array
    {
        $days = [];
        for ($day = self::date($from), $last = self::date($to); $day->lessThanOrEqualTo($last); $day = $day->addDay()) {
            $days[] = $day->toDateString();
        }

        return $days;
    }

    /**
     * first moment kept in detail (§9.12): the first day of the month of ($now - $months). Months of the UTC
     * calendar, unlike the days of the demo: the analytics bucket the orders by UTC month (SqlBuckets), so a
     * month is either all detail or all monthly aggregate in every chart (App\Demo\MonthlyStats).
     */
    public static function retentionStart(CarbonInterface $now, ?int $months = null): CarbonImmutable
    {
        $months ??= (int) config('demo_data.retention_months');

        return CarbonImmutable::instance($now)->utc()->startOfMonth()->subMonthsNoOverflow($months);
    }

    /** first given ISO weekday (1 = Monday … 7 = Sunday) of a month: recurring rules such as holidays */
    public static function firstWeekdayOfMonth(int $year, int $month, int $isoWeekday): CarbonImmutable
    {
        $day = CarbonImmutable::create($year, $month, 1, 0, 0, 0, self::TIMEZONE);

        return $day->addDays(($isoWeekday - $day->dayOfWeekIso + 7) % 7);
    }
}
