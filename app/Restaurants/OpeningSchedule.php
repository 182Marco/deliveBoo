<?php

namespace App\Restaurants;

use App\Restaurant;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The opening hours of one restaurant as real intervals in time (.claude/plans/PIANO_PARTENZA_ORDINI.md).
 * Hours are local times of Zurich (Restaurant::TIMEZONE), weekday 0 = Monday, closes_at <= opens_at =
 * the service ends after midnight. Same rule as the scope Restaurant::openAt, on hours already loaded.
 * A restaurant without hours is treated as always open: nothing is declared, so nothing is closed.
 */
class OpeningSchedule
{
    // an order can be scheduled from now up to 7 days ahead, on a 15 minute grid
    public const DAYS_AHEAD = 7;

    public const STEP_MINUTES = 15;

    /** @param iterable<object|array{weekday:int,opens_at:string,closes_at:string}> $services */
    public function __construct(private iterable $services) {}

    public static function of(Restaurant $restaurant): self
    {
        return new self($restaurant->openingHours);
    }

    public function hasHours(): bool
    {
        foreach ($this->services as $service) {
            return true;
        }

        return false;
    }

    public function isOpenAt(CarbonInterface $at): bool
    {
        if (! $this->hasHours()) {
            return true;
        }
        $at = CarbonImmutable::instance($at);
        foreach ($this->intervals($at->subDay(), $at->addDay()) as [$start, $end]) {
            if ($start <= $at && $at < $end) {
                return true;
            }
        }

        return false;
    }

    // $at itself when open, otherwise the start of the next service (null = no service within a week)
    public function nextOpening(CarbonInterface $at): ?CarbonImmutable
    {
        $at = CarbonImmutable::instance($at);
        if ($this->isOpenAt($at)) {
            return $at;
        }
        $starts = array_filter(
            array_map(fn ($interval) => $interval[0], $this->intervals($at, $at->addDays(self::DAYS_AHEAD + 1))),
            fn (CarbonImmutable $start) => $start > $at,
        );

        return $starts ? min($starts) : null;
    }

    /**
     * Departure times bookable from $from to $from + 7 days: every quarter of an hour (local clock) after $from
     * while the restaurant is open, grouped by local date: [['date' => 'Y-m-d', 'slots' => [['at' => ISO, 'time' => 'H:i']]]].
     * Every local day from today to today + 7 is listed, a closed one with no slots.
     */
    public function departureSlots(CarbonInterface $from): array
    {
        $from = CarbonImmutable::instance($from);
        $limit = $from->addDays(self::DAYS_AHEAD);
        $slots = [];
        $intervals = $this->hasHours()
            ? $this->intervals($from->subDay(), $limit)
            : [[$from, $limit->addSecond()]];
        foreach ($intervals as [$start, $end]) {
            for ($slot = $this->alignUp(max($start, $from->addSecond())); $slot < $end && $slot <= $limit; $slot = $slot->addMinutes(self::STEP_MINUTES)) {
                $slots[$slot->getTimestamp()] = $slot;
            }
        }
        ksort($slots);

        $days = [];
        $last = $limit->setTimezone(Restaurant::TIMEZONE)->toDateString();
        for ($day = $from->setTimezone(Restaurant::TIMEZONE)->startOfDay(); $day->toDateString() <= $last; $day = $day->addDay()) {
            $days[$day->toDateString()] = [];
        }
        foreach ($slots as $slot) {
            $local = $slot->setTimezone(Restaurant::TIMEZONE);
            $days[$local->toDateString()][] = ['at' => $slot->utc()->toIso8601ZuluString(), 'time' => $local->format('H:i')];
        }

        return array_map(fn ($date, $daySlots) => ['date' => $date, 'slots' => $daySlots], array_keys($days), $days);
    }

    /**
     * When an order leaves (.claude/plans/PIANO_PARTENZA_ORDINI.md), the only rule: null = at once (the restaurant is
     * open), the next opening when it is closed, or the time chosen by the customer when it is within 7 days and the
     * restaurant is open then (false = the chosen time is refused). A chosen time already gone = the default.
     */
    public function departure(?string $chosen, CarbonImmutable $now): CarbonImmutable|false|null
    {
        if ($chosen !== null) {
            $at = CarbonImmutable::parse($chosen)->utc()->startOfMinute();
            if ($at > $now) {
                return $at <= $now->addDays(self::DAYS_AHEAD) && $this->isOpenAt($at) ? $at : false;
            }
        }
        $next = $this->nextOpening($now);

        return $next === null || $next->equalTo($now) ? null : $next;
    }

    /**
     * The moment the promotions are evaluated on (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §2.2): the departure
     * of the order, always a real instant ($now when it leaves at once). Unlike departure(), a chosen time that is not
     * valid is ignored and the default is used: the bag and the quote never fail on it, the payment does.
     */
    public function servedAt(?string $chosen, CarbonImmutable $now): CarbonImmutable
    {
        $departure = $this->departure($chosen, $now);
        if ($departure === false) {
            $departure = $this->departure(null, $now);
        }

        return $departure ?? $now;
    }

    // [start, end] of every service starting on a local day from the day of $from to the day of $to
    private function intervals(CarbonInterface $from, CarbonInterface $to): array
    {
        $day = CarbonImmutable::instance($from)->setTimezone(Restaurant::TIMEZONE)->startOfDay();
        $last = CarbonImmutable::instance($to)->setTimezone(Restaurant::TIMEZONE)->startOfDay();
        $intervals = [];
        for (; $day <= $last; $day = $day->addDay()) {
            foreach ($this->services as $service) {
                $service = (object) $service;
                if ((int) $service->weekday !== $day->dayOfWeekIso - 1) {
                    continue;
                }
                $start = $day->setTimeFromTimeString($service->opens_at);
                $end = $day->setTimeFromTimeString($service->closes_at);
                if ($end <= $start) {
                    // a service that ends after midnight: the closing time is read on the NEXT day's clock (adding a day to this day's
                    // closing time would be an hour late on the night the clocks go forward, when 02:00 does not exist on the first day)
                    $end = $day->addDay()->setTimeFromTimeString($service->closes_at);
                }
                $intervals[] = [$start->utc(), $end->utc()];
            }
        }

        return $intervals;
    }

    // the next quarter of an hour of the local clock (itself when already on it)
    private function alignUp(CarbonImmutable $at): CarbonImmutable
    {
        $local = $at->setTimezone(Restaurant::TIMEZONE)->startOfMinute();
        if ($local < $at) {
            $local = $local->addMinute();
        }
        $extra = $local->minute % self::STEP_MINUTES;

        return ($extra ? $local->addMinutes(self::STEP_MINUTES - $extra) : $local)->utc();
    }
}
