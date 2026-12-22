<?php

namespace App\Platform;

use App\Analytics\FeeRevenue;
use App\Analytics\Period;
use Illuminate\Support\Facades\DB;

/**
 * How much of the platform's turnover depends on a few restaurants (admin question: "are we too dependent on the big ones?").
 * Computed on the server from the COMPLETED orders, frozen months included (FeeRevenue/Archive), so the model never ranks or divides.
 *
 * Definitions (stated in the result):
 *  - gmv        = price of completed orders (paid and delivered): what customers paid, NOT Foodsy revenue; discounts are already inside `price`
 *  - fee        = what the ACTIVE fee schedule gives on that gmv per restaurant and month (App\Analytics\FeeRevenue). The database does NOT
 *                 store a commission collected per order: this is the applied schedule, never an amount that was recorded as collected
 *  - HHI        = sum of squared shares in percent points (0-10000); 1/HHI = the number of equal partners that would give the same concentration
 * Segments are by RANK of the restaurant on gmv (top 10%, next 40%, bottom 50%), a neutral split that does not depend on any threshold.
 */
final class Concentration
{
    /** @return array<string, mixed> */
    public static function analyse(Period $period): array
    {
        $rows = FeeRevenue::restaurantMonths($period);
        $by = [];
        $months = [];
        $estimated = false;
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $by[$id] ??= ['id' => $id, 'orders' => 0, 'gmv' => 0.0, 'fee' => 0.0, 'active_months' => 0];
            $by[$id]['orders'] += $r['orders'];
            $by[$id]['gmv'] += $r['turnover'];
            $by[$id]['fee'] += $r['fee'];
            $by[$id]['active_months']++;
            $months[$r['month']][$id] = ($months[$r['month']][$id] ?? 0.0) + $r['turnover'];
            $estimated = $estimated || $r['estimated'];
        }
        $gmv = round(array_sum(array_column($by, 'gmv')), 2);
        $orders = array_sum(array_column($by, 'orders'));
        $fees = round(array_sum(array_column($by, 'fee')), 2);
        if ($by === [] || $gmv <= 0) {
            return ['status' => 'no_completed_orders', 'period' => self::period($period), 'note' => 'No completed orders in this period: nothing to analyse. Do not substitute menu prices, ratings or restaurant counts for revenue.'];
        }

        $info = DB::table('restaurants')->whereIn('id', array_keys($by))->get(['id', 'name', 'city'])->keyBy('id');
        $cuisine = self::primaryCuisine(array_keys($by));
        usort($by, fn ($a, $b) => [$b['gmv'], $a['id']] <=> [$a['gmv'], $b['id']]);
        $n = count($by);
        $share = fn (float $v, float $total) => $total > 0 ? round($v / $total, 4) : null;
        $top = fn (int $k) => $share(array_sum(array_column(array_slice($by, 0, $k), 'gmv')), $gmv);
        $feeTop = fn (int $k) => $share(array_sum(array_column(array_slice($by, 0, $k), 'fee')), $fees);

        $list = [];
        foreach ($by as $i => $r) {
            $list[] = ['rank' => $i + 1, 'restaurant' => $info[$r['id']]->name ?? ('#'.$r['id']), 'city' => $info[$r['id']]->city ?? null, 'cuisine' => $cuisine[$r['id']] ?? null,
                'orders' => $r['orders'], 'gmv' => round($r['gmv'], 2), 'gmv_share' => $share($r['gmv'], $gmv), 'avg_order' => $r['orders'] > 0 ? round($r['gmv'] / $r['orders'], 2) : null,
                'fee_under_current_schedule' => round($r['fee'], 2), 'fee_share' => $share($r['fee'], $fees), 'active_months' => $r['active_months']];
        }

        $bounds = [['top_10_percent', 0, max(1, (int) ceil($n * 0.1))], ['next_40_percent', max(1, (int) ceil($n * 0.1)), (int) ceil($n * 0.5)], ['bottom_50_percent', (int) ceil($n * 0.5), $n]];
        $segments = [];
        foreach ($bounds as [$name, $from, $to]) {
            $slice = array_slice($by, $from, max(0, $to - $from));
            if ($slice === []) {
                continue;
            }
            $g = array_sum(array_column($slice, 'gmv'));
            $o = array_sum(array_column($slice, 'orders'));
            $f = array_sum(array_column($slice, 'fee'));
            $segments[] = ['segment' => $name, 'restaurants' => count($slice), 'orders' => $o, 'gmv' => round($g, 2), 'gmv_share' => $share($g, $gmv), 'avg_order' => $o > 0 ? round($g / $o, 2) : null,
                'avg_gmv_per_restaurant' => round($g / count($slice), 2), 'fee_under_current_schedule' => round($f, 2), 'fee_share' => $share($f, $fees),
                'effective_fee_rate' => $g > 0 ? round($f / $g, 4) : null];
        }

        $trend = [];
        ksort($months);
        foreach ($months as $month => $per) {
            arsort($per);
            $total = array_sum($per);
            $trend[] = ['month' => $month, 'restaurants' => count($per), 'gmv' => round($total, 2), 'top1_share' => $share(array_sum(array_slice($per, 0, 1)), $total),
                'top3_share' => $share(array_sum(array_slice($per, 0, 3)), $total), 'hhi' => self::hhi(array_values($per))];
        }

        $hhi = self::hhi(array_column($by, 'gmv'));

        return [
            'status' => 'ok',
            'definitions' => [
                'gmv' => 'Gross value of COMPLETED orders (paid and delivered), what customers paid. It is NOT Foodsy revenue and NOT restaurant profit.',
                'fee_under_current_schedule' => 'What the active fee model ('.FeeSchedule::load()->label().') gives on that gmv. The database stores no commission collected per order, so this is the schedule applied to the orders, not a recorded collection.',
                'hhi' => 'Sum of squared gmv shares in percentage points (0-10000). Below 1500 = not concentrated, 1500-2500 = moderate, above 2500 = highly concentrated (conventional reading).',
                'segments' => 'By rank of gmv in the period; not a commercial classification.',
                'cuisine' => 'The first cuisine type listed for the restaurant.',
            ],
            'period' => self::period($period) + ['partial_months' => ! ($period->from->day === 1 && $period->to->isSameDay($period->to->endOfMonth())), 'orders' => 'completed orders only (paid and delivered); cancelled, failed and pending are excluded; months are UTC calendar months'],
            'totals' => ['restaurants_with_completed_orders' => $n, 'orders' => $orders, 'gmv' => $gmv, 'avg_order' => $orders > 0 ? round($gmv / $orders, 2) : null, 'fee_under_current_schedule' => $fees,
                'effective_fee_rate' => round($fees / $gmv, 4), 'estimated_months_included' => $estimated],
            'concentration' => ['top1' => $top(1), 'top3' => $top(3), 'top5' => $top(5), 'top10' => $n >= 10 ? $top(10) : null, 'top_10_percent_of_restaurants' => $n >= 10 ? $top((int) ceil($n * 0.1)) : null,
                'fee_top1' => $feeTop(1), 'fee_top3' => $feeTop(3), 'fee_top5' => $feeTop(5), 'hhi' => $hhi, 'equivalent_equal_partners' => $hhi > 0 ? round(10000 / $hhi, 1) : null],
            'exposure_if_lost' => array_map(fn (int $k) => ['largest_partners_lost' => $k, 'gmv_lost_share' => $top($k), 'fee_lost_share' => $feeTop($k)], array_values(array_filter([1, 3, 5], fn ($k) => $k < $n))),
            'segments' => $segments,
            'by_city' => self::group($by, fn ($r) => $info[$r['id']]->city ?? 'unknown', $gmv, $fees),
            'by_cuisine' => self::group($by, fn ($r) => $cuisine[$r['id']] ?? 'unknown', $gmv, $fees),
            'by_month' => $trend,
            'top_restaurants' => array_slice($list, 0, 15),
            'not_available' => ['fees actually collected per order or month (no such record)', 'refunds (the database has no refund record; cancelled orders are counted apart and are not in gmv)', 'restaurant churn or elasticity', 'delivery costs (only a fixed simulated cost exists)'],
        ];
    }

    /** @param list<float|int> $values */
    public static function hhi(array $values): float
    {
        $total = array_sum($values);

        return $total > 0 ? round(array_sum(array_map(fn ($v) => ($v / $total * 100) ** 2, $values)), 1) : 0.0;
    }

    /** @return array<string, mixed> */
    private static function period(Period $period): array
    {
        return ['from' => $period->from->toDateString(), 'to' => $period->to->toDateString()];
    }

    /** @return array<int, string> restaurant id => the first cuisine type */
    private static function primaryCuisine(array $ids): array
    {
        $out = [];
        foreach (DB::table('restaurant_type as rt')->join('types as t', 't.id', '=', 'rt.type_id')->whereIn('rt.restaurant_id', $ids)->orderBy('rt.restaurant_id')->orderBy('t.id')->get(['rt.restaurant_id as rid', 't.name']) as $r) {
            $out[(int) $r->rid] ??= (string) $r->name;
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function group(array $by, callable $key, float $gmv, float $fees): array
    {
        $groups = [];
        foreach ($by as $r) {
            $k = (string) $key($r);
            $groups[$k] ??= ['gmv' => 0.0, 'orders' => 0, 'fee' => 0.0, 'restaurants' => 0, 'largest' => 0.0];
            $groups[$k]['gmv'] += $r['gmv'];
            $groups[$k]['orders'] += $r['orders'];
            $groups[$k]['fee'] += $r['fee'];
            $groups[$k]['restaurants']++;
            $groups[$k]['largest'] = max($groups[$k]['largest'], $r['gmv']);
        }
        uasort($groups, fn ($a, $b) => $b['gmv'] <=> $a['gmv']);
        $out = [];
        foreach (array_slice($groups, 0, 12, true) as $name => $g) {
            $out[] = ['name' => $name, 'restaurants' => $g['restaurants'], 'orders' => $g['orders'], 'gmv' => round($g['gmv'], 2), 'gmv_share' => $gmv > 0 ? round($g['gmv'] / $gmv, 4) : null,
                'fee_under_current_schedule' => round($g['fee'], 2), 'largest_restaurant_share_of_group' => $g['gmv'] > 0 ? round($g['largest'] / $g['gmv'], 4) : null];
        }

        return $out;
    }
}
