<?php

namespace App\Demo;

use App\Analytics\OrderMetrics;
use App\Analytics\SqlBuckets;
use App\Order;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The monthly aggregates of stats_monthly (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §9.12): computed from the
 * detail with the same definitions as App\Analytics\OrderMetrics and RestaurantMetrics, so that a frozen month
 * read from here gives the numbers the detail gave. Written only by foodsy:demo:maintain, in a fixed order:
 * recompute the closed open months (upsert: never adds up) → verify the months leaving the retention window →
 * freeze them → prune their demo detail (App\Demo\Pruning). Months are UTC calendar months, as the buckets of
 * the analytics (SqlBuckets): a month is either all detail or all aggregate in every chart.
 *
 * Three scopes per month: each restaurant ("r:<id>", "r:none" when the restaurant was deleted), each owner
 * ("o:<id>": distinct customers of a group cannot be summed from its restaurants) and the platform ("all").
 */
final class MonthlyStats
{
    public const TABLE = 'stats_monthly';

    public const OPEN = 'open';

    public const FROZEN = 'frozen';

    // the additive order columns, named as in OrderMetrics::aggregates()
    public const ORDER_FIELDS = [
        'completed_orders', 'completed_value', 'in_progress_orders', 'in_progress_value', 'cancelled_orders',
        'cancelled_value', 'failed_orders', 'failed_value', 'gross_orders', 'gross_value',
    ];

    public const FIELDS = [
        ...self::ORDER_FIELDS,
        'customers', 'new_customers', 'reviews', 'rating_sum', 'delivered', 'delivery_minutes_sum', 'checksum',
    ];

    /** "2026-03" → the UTC moment the month starts */
    public static function start(string $month): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m', $month, 'UTC');
    }

    public static function key(CarbonInterface $moment): string
    {
        return CarbonImmutable::instance($moment)->utc()->format('Y-m');
    }

    /** every month from $from to $to, both included */
    public static function months(string $from, string $to): array
    {
        $months = [];
        for ($m = self::start($from), $last = self::start($to); $m->lessThanOrEqualTo($last); $m = $m->addMonthNoOverflow()) {
            $months[] = $m->format('Y-m');
        }

        return $months;
    }

    /** the months that ended before $now, from the month of the first order: [] on an empty database */
    public static function closedMonths(CarbonInterface $now): array
    {
        $first = DB::table('orders')->min('created_at');
        $last = CarbonImmutable::instance($now)->utc()->startOfMonth()->subMonthNoOverflow();
        if ($first === null || self::start(self::key(CarbonImmutable::parse($first, 'UTC')))->greaterThan($last)) {
            return [];
        }

        return self::months(self::key(CarbonImmutable::parse($first, 'UTC')), $last->format('Y-m'));
    }

    public static function frozenMonths(): array
    {
        return DB::table(self::TABLE)->where('status', self::FROZEN)->distinct()->orderBy('month')->pluck('month')->all();
    }

    /**
     * the aggregates of $months computed from the detail: "scope_key|month" => row (FIELDS + scope columns).
     * Five grouped queries per scope, each over the whole range at once.
     */
    public static function compute(array $months): array
    {
        if ($months === []) {
            return [];
        }
        sort($months);
        $from = self::start($months[0]);
        $to = self::start(end($months))->addMonthNoOverflow();
        $wanted = array_flip($months);
        $month = SqlBuckets::period('month', 'o.created_at');
        $rows = [];

        foreach (self::scopes() as $scope) {
            $base = fn () => DB::table('orders as o')
                ->leftJoin('restaurants as r', 'r.id', '=', 'o.restaurant_id')
                ->where('o.created_at', '>=', $from->toDateTimeString())
                ->where('o.created_at', '<', $to->toDateTimeString())
                ->whereIn('o.status', [Order::PAID, Order::FAILED])
                ->when($scope['where'], fn (Builder $q, string $where) => $q->whereRaw($where));
            // the constant of the "all" scope is not a GROUP BY term (PostgreSQL rejects it, MySQL reads a number as a position)
            $by = $scope['constant'] ?? false ? '' : "{$scope['id']}, ";
            $group = fn (Builder $q) => $q->groupByRaw("{$by}{$month}");
            $select = "{$scope['id']} AS sid, {$month} AS month";

            foreach ($group($base()->selectRaw("{$select}, MAX(r.user_id) AS owner, ".OrderMetrics::aggregates().', COUNT(*) AS n, SUM(o.price) AS total'))->get() as $r) {
                if (! isset($wanted[$r->month])) {
                    continue;
                }
                $row = ['scope_key' => $scope['key']($r->sid), 'month' => $r->month,
                    'restaurant_id' => $scope['restaurant']($r->sid), 'owner_id' => $scope['owner']($r)];
                foreach (self::ORDER_FIELDS as $field) {
                    $row[$field] = $r->{$field};
                }
                $row['customers'] = $r->customers;
                $row['checksum'] = $r->n.':'.self::money($r->total);
                $rows[$row['scope_key'].'|'.$r->month] = $row + ['new_customers' => 0, 'reviews' => 0, 'rating_sum' => 0, 'delivered' => 0, 'delivery_minutes_sum' => 0];
            }

            $add = function (iterable $results, array $fields) use (&$rows, $scope) {
                foreach ($results as $r) {
                    $key = $scope['key']($r->sid).'|'.$r->month;
                    if (isset($rows[$key])) {
                        foreach ($fields as $field) {
                            $rows[$key][$field] = $r->{$field};
                        }
                    }
                }
            };

            // new = first paid order ever within the scope, as OrderMetrics::customers()
            $first = DB::table('orders as o')->leftJoin('restaurants as r', 'r.id', '=', 'o.restaurant_id')
                ->where('o.status', Order::PAID)
                ->when($scope['where'], fn (Builder $q, string $where) => $q->whereRaw($where))
                ->selectRaw("{$scope['id']} AS sid, o.customer_email, MIN(o.created_at) AS first_at")
                ->groupByRaw(($scope['constant'] ?? false ? '' : "{$scope['id']}, ").'o.customer_email');
            $firstMonth = SqlBuckets::period('month', 'f.first_at');
            $add($group($base()->whereRaw(OrderMetrics::GROSS)
                ->joinSub($first, 'f', fn ($j) => $j->on('f.customer_email', '=', 'o.customer_email')->whereRaw("f.sid = {$scope['id']}"))
                ->selectRaw("{$select}, COUNT(DISTINCT CASE WHEN {$firstMonth} = {$month} THEN o.customer_email END) AS new_customers"))
                ->get(), ['new_customers']);

            // reviews by the month of their order, hidden ones excluded, as RestaurantMetrics::reviews()
            $add($group($base()->join('reviews as v', 'v.order_id', '=', 'o.id')->whereNull('v.hidden_at')
                ->selectRaw("{$select}, COUNT(*) AS reviews, SUM(v.rating) AS rating_sum"))->get(), ['reviews', 'rating_sum']);

            $minutes = SqlBuckets::minutesBetween('o.created_at', 'o.delivered_at');
            $add($group($base()->whereRaw(OrderMetrics::COMPLETED)->whereNotNull('o.delivered_at')
                ->selectRaw("{$select}, COUNT(*) AS delivered, SUM({$minutes}) AS delivery_minutes_sum"))->get(), ['delivered', 'delivery_minutes_sum']);
        }

        ksort($rows);

        return array_map(self::normalize(...), $rows);
    }

    /** the stored rows of $months, same shape as compute() */
    public static function stored(array $months): array
    {
        $rows = [];
        foreach (DB::table(self::TABLE)->whereIn('month', $months)->get() as $r) {
            $rows[$r->scope_key.'|'.$r->month] = self::normalize((array) $r);
        }
        ksort($rows);

        return $rows;
    }

    /**
     * writes the computed rows of open months (upsert on scope_key + month: replaces, never adds up) and removes
     * the open rows of those months that have no detail any more. Frozen months are never written.
     */
    public static function write(array $rows, array $months): int
    {
        $months = array_values(array_diff($months, self::frozenMonths()));
        if ($months === []) {
            return 0;
        }
        $wanted = array_flip($months);
        $now = now()->utc()->toDateTimeString();
        $rows = array_values(array_filter($rows, fn ($r) => isset($wanted[$r['month']])));
        $columns = ['restaurant_id', 'owner_id', ...self::FIELDS, 'updated_at'];

        DB::transaction(function () use ($rows, $months, $now, $columns) {
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table(self::TABLE)->upsert(
                    array_map(fn ($r) => $r + ['status' => self::OPEN, 'created_at' => $now, 'updated_at' => $now], $chunk),
                    ['scope_key', 'month'],
                    $columns,
                );
            }
            $keep = [];
            foreach ($rows as $r) {
                $keep[$r['month']][] = $r['scope_key'];
            }
            foreach ($months as $month) {
                DB::table(self::TABLE)->where('month', $month)->where('status', self::OPEN)
                    ->whereNotIn('scope_key', $keep[$month] ?? [])->delete();
            }
        });

        return count($rows);
    }

    /**
     * the months whose stored rows differ from the detail (values, checksum, missing or extra rows).
     * $fresh = compute($months) when the caller already has it.
     */
    public static function mismatches(array $months, ?array $fresh = null): array
    {
        $fresh ??= self::compute($months);
        $stored = self::stored($months);
        $bad = [];
        foreach (array_unique([...array_keys($fresh), ...array_keys($stored)]) as $key) {
            if (self::comparable($fresh[$key] ?? null) !== self::comparable($stored[$key] ?? null)) {
                $bad[substr($key, strrpos($key, '|') + 1)] = true;
            }
        }
        $bad = array_keys($bad);
        sort($bad);

        return $bad;
    }

    public static function freeze(array $months): int
    {
        return DB::table(self::TABLE)->whereIn('month', $months)->where('status', self::OPEN)
            ->update(['status' => self::FROZEN, 'frozen_at' => now()->utc()->toDateTimeString()]);
    }

    /** the three scopes: id expression (grouped on), extra where, then scope_key, restaurant_id and owner_id of a result */
    private static function scopes(): array
    {
        return [
            [
                'id' => 'COALESCE(o.restaurant_id, 0)', 'where' => null,
                'key' => fn ($sid) => (int) $sid === 0 ? 'r:none' : 'r:'.(int) $sid,
                'restaurant' => fn ($sid) => (int) $sid === 0 ? null : (int) $sid,
                'owner' => fn ($r) => $r->owner !== null ? (int) $r->owner : null,
            ],
            [
                'id' => 'r.user_id', 'where' => 'r.user_id IS NOT NULL',
                'key' => fn ($sid) => 'o:'.(int) $sid,
                'restaurant' => fn () => null,
                'owner' => fn ($r) => (int) $r->sid,
            ],
            [
                // a string constant: GROUP BY 0 would mean "the column at position 0"
                'id' => "'all'", 'constant' => true, 'where' => null,
                'key' => fn () => 'all',
                'restaurant' => fn () => null,
                'owner' => fn () => null,
            ],
        ];
    }

    /** integers as int, amounts as strings with two decimals: equal rows compare equal on MySQL and SQLite */
    private static function normalize(array $row): array
    {
        $out = [
            'scope_key' => (string) $row['scope_key'],
            'month' => (string) $row['month'],
            'restaurant_id' => isset($row['restaurant_id']) ? (int) $row['restaurant_id'] : null,
            'owner_id' => isset($row['owner_id']) ? (int) $row['owner_id'] : null,
        ];
        foreach (self::FIELDS as $field) {
            $value = $row[$field] ?? 0;
            $out[$field] = match (true) {
                $field === 'checksum' => (string) $value,
                str_ends_with($field, '_value') => self::money($value),
                default => (int) $value,
            };
        }

        return $out;
    }

    /** what verification compares: the numbers, not the owner (a restaurant may change hands) */
    private static function comparable(?array $row): ?array
    {
        return $row === null ? null : array_intersect_key($row, array_flip(['scope_key', 'month', 'restaurant_id', ...self::FIELDS]));
    }

    private static function money(mixed $value): string
    {
        return number_format(round((float) $value, 2), 2, '.', '');
    }
}
