<?php

namespace App\Analytics;

use App\Platform\FeeSchedule;

/**
 * Platform revenue (the fee) of a period per restaurant and month, from FeeSchedule: the one place where the
 * dashboards turn orders into fees (.claude/plans/PIANO_FEE_PIATTAFORMA.md). With the "legacy" model nothing is
 * calculated here: OrderMetrics keeps its flat rate, so the numbers stay the same as before the fees existed.
 *
 * - Months in the detail: exact (the fixed fee is summed order by order in SQL).
 * - Months frozen in stats_monthly: the progressive part is exact; the fixed part is an ESTIMATE
 *   (orders × the fee of the bracket of the average order), flagged `estimated`: the amounts of single orders
 *   do not survive the freeze and are never invented.
 * - Brackets apply to the turnover that the restaurant has in the month INSIDE the selected period: a period that
 *   starts or ends in the middle of a month sees a partial month (`partial_months`).
 */
final class FeeRevenue
{
    /** the schedule is not the flat legacy rate: the fee must be computed per restaurant and month */
    public static function active(): bool
    {
        return FeeSchedule::load()->effectiveModel() !== 'legacy';
    }

    /**
     * @return array<int, array{id: int, month: string, orders: int, turnover: float, fixed: float, fee: float, estimated: bool, capped: bool}>
     */
    public static function restaurantMonths(Period $period, ?int $restaurantId = null): array
    {
        $schedule = FeeSchedule::load();
        $month = SqlBuckets::period('month', 'o.created_at');
        $query = OrderMetrics::orders($period)->whereRaw(OrderMetrics::COMPLETED)->whereNotNull('o.restaurant_id')
            ->when($restaurantId, fn ($q, int $id) => $q->where('o.restaurant_id', $id));
        $rows = $query
            ->selectRaw("o.restaurant_id AS id, {$month} AS month, COUNT(*) AS orders, SUM(o.price) AS turnover, SUM(".self::fixedSql($schedule).') AS fixed')
            ->groupBy('o.restaurant_id')->groupByRaw($month)->orderBy('o.restaurant_id')->orderByRaw($month)->get();

        $out = [];
        foreach ($rows as $r) {
            $out[] = self::row($schedule, (int) $r->id, (string) $r->month, (int) $r->orders, (float) $r->turnover, (float) $r->fixed, false);
        }
        foreach (Archive::restaurantMonths($period) as $r) {
            if ($restaurantId !== null && (int) $r['restaurant_id'] !== $restaurantId) {
                continue;
            }
            $orders = (int) $r['completed_orders'];
            $turnover = (float) $r['completed_value'];
            // estimate: the amounts of the single orders of a frozen month are gone
            $fixed = $schedule->usesFixed() && $orders > 0 ? $orders * $schedule->fixedFor($turnover / $orders) : 0.0;
            $out[] = self::row($schedule, (int) $r['restaurant_id'], (string) $r['month'], $orders, $turnover, $fixed, $schedule->usesFixed());
        }

        return $out;
    }

    private static function row(FeeSchedule $schedule, int $id, string $month, int $orders, float $turnover, float $fixed, bool $estimated): array
    {
        $nominal = $schedule->monthFee($turnover, round($fixed, 2));
        $uncapped = new FeeSchedule($schedule->effectiveModel(), $schedule->fixed, $schedule->progressive, null, null, $schedule->legacyRate());

        return [
            'id' => $id, 'month' => $month, 'orders' => $orders, 'turnover' => round($turnover, 2), 'fixed' => round($fixed, 2),
            'fee' => $nominal, 'estimated' => $estimated, 'capped' => $nominal < $uncapped->monthFee($turnover, round($fixed, 2)),
        ];
    }

    /** CASE WHEN of the fixed brackets over the order amount (numbers come from decimal columns cast to float) */
    private static function fixedSql(FeeSchedule $schedule): string
    {
        if (! $schedule->usesFixed()) {
            return '0';
        }
        $n = fn (float $v) => number_format($v, 2, '.', '');
        $cases = array_map(fn (array $b) => 'WHEN o.price >= '.$n($b['from']).($b['to'] === null ? '' : ' AND o.price < '.$n($b['to'])).' THEN '.$n($b['value']), $schedule->fixed);

        return 'CASE '.implode(' ', $cases).' ELSE 0 END';
    }

    /** restaurant id => fee of the period */
    public static function byRestaurant(Period $period): array
    {
        $out = [];
        foreach (self::restaurantMonths($period) as $r) {
            $out[$r['id']] = round(($out[$r['id']] ?? 0) + $r['fee'], 2);
        }

        return $out;
    }

    /** month => fee, and month => turnover (the base of the allocation to days and weeks); one restaurant if given */
    public static function byMonth(Period $period, ?int $restaurantId = null): array
    {
        $fee = [];
        $turnover = [];
        foreach (self::restaurantMonths($period, $restaurantId) as $r) {
            $fee[$r['month']] = round(($fee[$r['month']] ?? 0) + $r['fee'], 2);
            $turnover[$r['month']] = round(($turnover[$r['month']] ?? 0) + $r['turnover'], 2);
        }

        return [$fee, $turnover];
    }

    /**
     * The fee of a day, week or month bucket: fees are monthly, so a finer bucket gets the share of its month
     * (month fee ÷ month turnover × the bucket's own completed value).
     */
    public static function allocate(string $bucket, string $granularity, float $completedValue, array $feeByMonth, array $turnoverByMonth): float
    {
        $month = substr($bucket, 0, 7);
        if ($granularity === 'month') {
            return (float) ($feeByMonth[$month] ?? 0);
        }

        return ($turnoverByMonth[$month] ?? 0) > 0 ? round($completedValue * $feeByMonth[$month] / $turnoverByMonth[$month], 2) : 0.0;
    }

    /** the whole period: fee, whether any month is an estimate or cut by the cap, and whether the period cuts a month */
    public static function total(Period $period, ?int $restaurantId = null): array
    {
        $fee = 0.0;
        $estimated = false;
        $capped = 0;
        foreach (self::restaurantMonths($period, $restaurantId) as $r) {
            $fee += $r['fee'];
            $estimated = $estimated || $r['estimated'];
            $capped += $r['capped'] ? 1 : 0;
        }

        return [
            'fee' => round($fee, 2),
            'estimated' => $estimated,
            'capped_restaurant_months' => $capped,
            'partial_months' => ! ($period->from->day === 1 && $period->to->isSameDay($period->to->endOfMonth())),
        ];
    }
}
