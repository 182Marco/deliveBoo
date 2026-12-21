<?php

namespace App\Platform;

use App\Analytics\OrderMetrics;
use App\Analytics\Period;
use App\Demo\DemoLock;
use App\Demo\DemoState;
use Illuminate\Support\Facades\DB;

/**
 * What the Strategic Pricing Advisor may say about the data it works on (.claude/plans/PIANO_FEE_PIATTAFORMA.md).
 * Only verifiable facts about the dataset present at the moment of the call, and labels derived from the thresholds of
 * config('platform.advisor.*') (working values, not statistical tests). There is no percentage of "confidence", and the
 * behavioural forecast is ALWAYS insufficient: the database holds no history of fees, no abandoned carts, no
 * activation/deactivation of restaurants. Nothing here caches: a refresh changes the answer on the next call.
 */
final class DataQuality
{
    public const SUFFICIENT = 'sufficient';

    public const INSUFFICIENT = 'insufficient';

    /** @return array<string, mixed> */
    public static function assess(FeeDataset $d): array
    {
        $cfg = config('platform.advisor');
        $facts = self::facts($d);
        $consistency = self::consistency($d->period);
        $inFlux = DemoLock::holder() !== null;
        $dataset = self::dataset();

        $accounting = $facts['orders'] >= $cfg['min_orders'] && $facts['restaurants'] >= $cfg['min_restaurants'];
        $coveredMonths = count(array_filter($facts['orders_by_month'], fn ($n) => $n >= $cfg['min_orders_per_month']));
        $historical = $coveredMonths >= $cfg['min_months'] && $facts['estimated_share'] <= $cfg['max_estimated_share'];

        $reasons = [];
        if (! $accounting) {
            $reasons[] = 'too_few_orders_or_restaurants';
        }
        if (! $historical) {
            $reasons[] = $coveredMonths < $cfg['min_months'] ? 'too_few_months' : 'too_much_estimated_history';
        }
        if ($dataset['synthetic']) {
            $reasons[] = 'synthetic_data';
        }
        if ($consistency['problems'] > 0) {
            $reasons[] = 'inconsistent_data';
        }
        if ($inFlux) {
            $reasons[] = 'data_in_flux';
        }
        $reasons[] = 'no_behavioural_data';

        $status = $d->isEmpty() ? 'insufficient_data' : ($inFlux ? 'data_in_flux' : 'ok');
        $reliability = match (true) {
            ! $accounting || $consistency['problems'] > 0 || $inFlux => 'low',
            ! $historical || $dataset['synthetic'] => 'medium',
            default => 'high',
        };
        // synthetic data caps what can be said about the real world, whatever the amount of rows: never "high" for a demo
        if ($dataset['synthetic'] && $reliability === 'high') {
            $reliability = 'medium';
        }

        return [
            'status' => $status,
            'dataset' => $dataset,
            'facts' => $facts,
            'consistency' => $consistency,
            'labels' => [
                'accounting_simulation' => $accounting ? self::SUFFICIENT : self::INSUFFICIENT,
                'historical_comparison' => $historical ? self::SUFFICIENT : self::INSUFFICIENT,
                // fixed rule: nothing in the database measures how customers or restaurants react to a fee
                'behavioural_forecast' => self::INSUFFICIENT,
            ],
            'reliability' => $reliability,
            'reasons' => $reasons,
            'thresholds' => $cfg,
            'missing_data' => ['fee_history_per_restaurant_month', 'abandoned_carts_with_amount', 'restaurant_activation_events', 'fee_experiments', 'real_operating_costs'],
        ];
    }

    /** @return array{synthetic: bool, demo_share: ?float} */
    public static function dataset(): array
    {
        $total = (int) DB::table('orders')->count();
        $demo = (int) DB::table('orders')->whereNotNull('demo_key')->count();

        return [
            'synthetic' => DemoState::install() !== null || $demo > 0,
            'demo_share' => $total > 0 ? round($demo / $total, 4) : null,
        ];
    }

    /** @return array<string, mixed> */
    public static function facts(FeeDataset $d): array
    {
        $byMonth = [];
        $frozenOrders = 0;
        $perRestaurant = [];
        foreach ($d->months as $m) {
            $byMonth[$m['month']] = ($byMonth[$m['month']] ?? 0) + $m['orders'];
            $perRestaurant[$m['id']] = ($perRestaurant[$m['id']] ?? 0) + $m['turnover'];
            $frozenOrders += $m['estimated'] ? $m['orders'] : 0;
        }
        ksort($byMonth);
        $orders = $d->orders();
        $monthly = array_column($d->months, 'turnover');
        sort($monthly);
        $amounts = $d->amounts();
        arsort($perRestaurant);
        $turnover = $d->turnover();
        $top = fn (int $n) => $turnover > 0 ? round(array_sum(array_slice($perRestaurant, 0, $n)) / $turnover, 4) : null;

        return [
            'orders' => $orders,
            'restaurants' => $d->restaurants(),
            'months' => count($byMonth),
            'orders_by_month' => $byMonth,
            'turnover' => $turnover,
            'average_order' => $orders > 0 ? round($turnover / $orders, 2) : null,
            'order_amount' => ['min' => $amounts[0] ?? null, 'median' => FeeDataset::quantile($amounts, 0.5), 'p90' => FeeDataset::quantile($amounts, 0.9), 'max' => $amounts ? end($amounts) : null],
            'restaurant_month_turnover' => ['min' => $monthly[0] ?? null, 'median' => FeeDataset::quantile($monthly, 0.5), 'max' => $monthly ? end($monthly) : null],
            'top_turnover_share' => ['top1' => $top(1), 'top3' => $top(3), 'top5' => $top(5)],
            'micro_orders' => array_sum(array_column($d->months, 'micro_orders')),
            'micro_threshold' => $d->micro,
            'estimated_share' => $orders > 0 ? round($frozenOrders / $orders, 4) : 0.0,
            'period' => ['from' => $d->period->from->toDateString(), 'to' => $d->period->to->toDateString()],
        ];
    }

    /** @return array{problems: int, orders_without_restaurant: int, orders_without_amount: int} */
    private static function consistency(Period $period): array
    {
        $base = fn () => OrderMetrics::orders($period)->whereRaw(OrderMetrics::COMPLETED);
        $noRestaurant = (int) $base()->whereNull('o.restaurant_id')->count();
        $noAmount = (int) $base()->where(fn ($q) => $q->whereNull('o.price')->orWhere('o.price', '<=', 0))->count();

        return ['problems' => $noRestaurant + $noAmount, 'orders_without_restaurant' => $noRestaurant, 'orders_without_amount' => $noAmount];
    }
}
