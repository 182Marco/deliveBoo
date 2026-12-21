<?php

namespace App\Analytics;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The frozen months of stats_monthly, read by the analytics instead of the detail
 * (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §9.12). Every month before boundary() is frozen: OrderMetrics::orders()
 * stops there, so an order kept in the database for those months (a person's order, the 2021 history) is never
 * counted twice. What survives a frozen month is monthly: orders and values by restaurant, distinct customers and new
 * customers of one scope in one month, reviews and stars, average delivery time. Days, weeks, hours, percentiles,
 * dishes, best customers and customers distinct over several months need the detail (the interface says so).
 *
 * A frozen month counts whole when the period touches it: aggregates cannot be cut by day.
 * Nothing is frozen on a database that is not a demo, or before the first upkeep that freezes: then nothing changes.
 */
final class Archive
{
    private const BOUNDARY_KEY = 'analytics:archive-boundary';

    /** the UTC start of the first month kept in detail, null when no month is frozen */
    public static function boundary(): ?CarbonImmutable
    {
        $month = Cache::remember(self::BOUNDARY_KEY, (int) config('platform.cache_seconds', 600), fn () => (string) DB::table('stats_monthly')
            ->where('status', 'frozen')->max('month'));

        return $month === '' ? null : CarbonImmutable::createFromFormat('!Y-m', $month, 'UTC')->addMonthNoOverflow();
    }

    /** after the upkeep froze new months */
    public static function forget(): void
    {
        Cache::forget(self::BOUNDARY_KEY);
    }

    /** the period reaches frozen months (some figures then cover only the detail) */
    public static function covers(Period $period): bool
    {
        $boundary = self::boundary();

        return $boundary !== null && $period->from->lessThan($boundary);
    }

    /**
     * one row per frozen month of the period for the scope as a whole: the restaurant, the owner's group, the
     * platform. With a city or cuisine filter the restaurant rows are summed: then distinct customers are unknown
     * (null), they cannot be added up across restaurants.
     *
     * @return Collection<string, array> month => fields
     */
    public static function totals(Period $period): Collection
    {
        if (! self::covers($period)) {
            return collect();
        }
        if ($period->restaurantId !== null || $period->ownerId !== null || ($period->city === null && $period->typeId === null)) {
            $key = $period->restaurantId !== null ? "r:{$period->restaurantId}" : ($period->ownerId !== null ? "o:{$period->ownerId}" : 'all');

            return self::months($period, DB::table('stats_monthly as s')->where('s.scope_key', $key))->get()
                ->mapWithKeys(fn ($r) => [$r->month => (array) $r]);
        }

        return self::restaurantRows($period)->groupBy('month')
            ->map(fn (Collection $rows) => [...self::sum($rows), 'customers' => null, 'new_customers' => null]);
    }

    /** the frozen months of the period summed per restaurant: restaurant id => additive fields */
    public static function byRestaurant(Period $period): array
    {
        if (! self::covers($period)) {
            return [];
        }

        return self::restaurantRows($period)->whereNotNull('restaurant_id')->groupBy('restaurant_id')
            ->map(fn (Collection $rows) => self::sum($rows))->all();
    }

    /** the frozen months of the period, one row per restaurant and month (restaurant_id, month, completed_orders, completed_value, …) */
    public static function restaurantMonths(Period $period): array
    {
        return self::covers($period) ? self::restaurantRows($period)->whereNotNull('restaurant_id')->values()->all() : [];
    }

    /** the additive fields of rows summed (customers are not additive and are left out) */
    public static function sum(iterable $rows): array
    {
        $fields = ['completed_orders', 'completed_value', 'in_progress_orders', 'in_progress_value', 'cancelled_orders', 'cancelled_value',
            'failed_orders', 'failed_value', 'gross_orders', 'gross_value', 'reviews', 'rating_sum', 'delivered', 'delivery_minutes_sum'];
        $total = array_fill_keys($fields, 0);
        foreach ($rows as $row) {
            foreach ($fields as $field) {
                $total[$field] += (float) ((array) $row)[$field];
            }
        }
        foreach ($total as $field => $value) {
            $total[$field] = str_ends_with($field, '_value') ? round($value, 2) : (int) $value;
        }

        return $total;
    }

    /** restaurant rows of the frozen months of the period, inside its scope and filters */
    private static function restaurantRows(Period $period): Collection
    {
        return self::months($period, DB::table('stats_monthly as s')->where('s.scope_key', 'like', 'r:%')
            ->leftJoin('restaurants as r', 'r.id', '=', 's.restaurant_id')
            ->when($period->restaurantId, fn (Builder $q, int $id) => $q->where('s.restaurant_id', $id))
            ->when($period->ownerId, fn (Builder $q, int $owner) => $q->where('s.owner_id', $owner))
            ->when($period->city, fn (Builder $q, string $city) => $q->where('r.city', $city))
            ->when($period->typeId, fn (Builder $q, int $type) => $q->whereExists(fn (Builder $e) => $e
                ->from('restaurant_type as rt')->whereColumn('rt.restaurant_id', 's.restaurant_id')->where('rt.type_id', $type))))
            ->get()->map(fn ($r) => (array) $r);
    }

    private static function months(Period $period, Builder $query): Builder
    {
        return $query->select('s.*')->where('s.status', 'frozen')
            ->where('s.month', '>=', $period->from->format('Y-m'))
            ->where('s.month', '<=', $period->to->format('Y-m'))
            ->where('s.month', '<', self::boundary()->format('Y-m'))
            ->orderBy('s.month');
    }
}
