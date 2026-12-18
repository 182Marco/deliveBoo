<?php

namespace App\Analytics;

use App\Database\Dialect;
use App\Order;
use App\Promotion;
use App\PromotionRedemption;
use App\Restaurant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What a promotion did (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §8). Base: its paid redemptions joined to their
 * orders with the same «counted order» rule as every other statistic (OrderMetrics::GROSS: paid and not cancelled;
 * cancelled orders count for the limits, not here). It says what the orders that used the promotion were worth, never
 * the revenue it generated: that would need a control group. No costs, so no margin or ROI.
 */
final class PromotionMetrics
{
    /** days after an order in which another one of the same customer counts as a return */
    public const RETURN_DAYS = 30;

    /**
     * What the demo archive kept of a campaign whose detail is gone (promotion_stats, written by App\Demo\Campaigns::archive):
     * the totals only, the figures that need the orders (tickets, returns, days, hours) are null or empty. Null when there is none.
     *
     * @return array<string, mixed>|null
     */
    public static function archived(string $promotionKey): ?array
    {
        $row = DB::table('promotion_stats')->where('promotion_key', $promotionKey)->first();
        if (! $row) {
            return null;
        }

        return [
            'uses' => (int) $row->redemptions, 'customers' => (int) $row->customers, 'discount' => round((float) $row->discount_total, 2),
            'gross' => round((float) $row->gross_value, 2), 'paid' => round((float) $row->paid_value, 2),
            'rate' => (float) $row->gross_value > 0 ? round((float) $row->discount_total / (float) $row->gross_value, 4) : null,
            'average_with' => null, 'average_without' => null, 'new_customers' => (int) $row->new_customers, 'returning' => null,
            'budget_used' => null, 'limit_used' => null, 'by_weekday' => array_fill(0, 7, 0), 'by_hour' => array_fill(0, 24, 0),
            'archived' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function forPromotion(Promotion $promotion, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $base = fn () => DB::table('promotion_redemptions as r')
            ->join('orders as o', 'o.id', '=', 'r.order_id')
            ->where('r.promotion_id', $promotion->id)->where('r.status', PromotionRedemption::PAID)
            ->whereRaw(OrderMetrics::GROSS);

        $totals = $base()->selectRaw(
            'COUNT(*) AS uses, COUNT(DISTINCT COALESCE('.Dialect::text('r.user_id').', r.customer_email)) AS customers, '
            .'COALESCE(SUM(r.discount), 0) AS discount, COALESCE(SUM(r.eligible_subtotal), 0) AS eligible, '
            .'COALESCE(SUM(COALESCE(o.subtotal, o.price)), 0) AS gross, COALESCE(SUM(o.price), 0) AS paid, '
            .'COALESCE(SUM(CASE WHEN r.first_order THEN 1 ELSE 0 END), 0) AS new_customers'
        )->first();
        $uses = (int) $totals->uses;
        if ($uses === 0 && $promotion->demo_key && ($kept = self::archived($promotion->demo_key)) && $kept['uses'] > 0) {
            return $kept;
        }

        [$withTicket, $withoutTicket] = self::tickets($promotion, $now);
        [$byDay, $byHour] = self::distribution($base()->pluck('r.served_at'));

        return [
            'uses' => $uses,
            'customers' => (int) $totals->customers,
            'discount' => round((float) $totals->discount, 2),
            // the value of the orders that used it, before the offers and as collected
            'gross' => round((float) $totals->gross, 2),
            'paid' => round((float) $totals->paid, 2),
            // discount over the value it acted on: the real rate, not the nominal one
            'rate' => $totals->eligible > 0 ? round((float) $totals->discount / (float) $totals->eligible, 4) : null,
            'average_with' => $withTicket,
            'average_without' => $withoutTicket,
            'new_customers' => (int) $totals->new_customers,
            'returning' => self::returning($promotion, $now),
            'budget_used' => $promotion->budget ? round(min(1, $promotion->discount_total / $promotion->budget), 4) : null,
            'limit_used' => $promotion->max_redemptions ? round(min(1, $promotion->redemptions_count / $promotion->max_redemptions), 4) : null,
            'by_weekday' => $byDay,
            'by_hour' => $byHour,
        ];
    }

    /**
     * Average order with the promotion and, in the same restaurant and over the same days, without it. Descriptive only:
     * the two groups were not drawn at random.
     *
     * @return array{0: float|null, 1: float|null}
     */
    private static function tickets(Promotion $promotion, CarbonImmutable $now): array
    {
        $from = $promotion->activated_at ?? $promotion->created_at;
        $to = $promotion->ends_at && $promotion->ends_at < $now ? $promotion->ends_at : $now;
        $orders = fn () => DB::table('orders as o')->where('o.restaurant_id', $promotion->restaurant_id)
            ->whereRaw(OrderMetrics::GROSS)->where('o.created_at', '>=', $from)->where('o.created_at', '<=', $to);
        $used = fn ($q) => $q->select('r.order_id')->from('promotion_redemptions as r')
            ->where('r.promotion_id', $promotion->id)->where('r.status', PromotionRedemption::PAID);

        $with = $orders()->whereIn('o.id', $used)->avg('o.price');
        $without = $orders()->whereNotIn('o.id', $used)->avg('o.price');

        return [$with === null ? null : round((float) $with, 2), $without === null ? null : round((float) $without, 2)];
    }

    /**
     * Customers (logged in) who ordered again at the restaurant within RETURN_DAYS of an order with the promotion. Only
     * orders old enough to have had the whole window count, so the figure does not grow just because time passes.
     */
    private static function returning(Promotion $promotion, CarbonImmutable $now): ?int
    {
        $cutoff = $now->subDays(self::RETURN_DAYS);
        $first = DB::table('promotion_redemptions as r')->join('orders as o', 'o.id', '=', 'r.order_id')
            ->where('r.promotion_id', $promotion->id)->where('r.status', PromotionRedemption::PAID)
            ->whereRaw(OrderMetrics::GROSS)->whereNotNull('r.user_id')->where('o.created_at', '<=', $cutoff)
            ->selectRaw('r.user_id, MIN(o.created_at) AS at, MIN(o.id) AS order_id')->groupBy('r.user_id')->get();
        if ($first->isEmpty()) {
            return null;
        }

        $later = DB::table('orders as o')->where('o.restaurant_id', $promotion->restaurant_id)->whereRaw(OrderMetrics::GROSS)
            ->whereIn('o.user_id', $first->pluck('user_id'))->where('o.created_at', '>=', $first->min('at'))
            ->get(['o.id', 'o.user_id', 'o.created_at'])->groupBy('user_id');

        return $first->filter(function ($row) use ($later) {
            $start = CarbonImmutable::parse($row->at, 'UTC');

            return ($later[$row->user_id] ?? collect())->contains(fn ($o) => (int) $o->id !== (int) $row->order_id
                && CarbonImmutable::parse($o->created_at, 'UTC') > $start
                && CarbonImmutable::parse($o->created_at, 'UTC') <= $start->addDays(self::RETURN_DAYS));
        })->count();
    }

    /**
     * Uses per day of the week (0 = Monday) and per hour, on the departure time and the clock of the restaurant.
     *
     * @return array{0: list<int>, 1: list<int>}
     */
    private static function distribution($servedAt): array
    {
        $days = array_fill(0, 7, 0);
        $hours = array_fill(0, 24, 0);
        foreach ($servedAt as $at) {
            $local = CarbonImmutable::parse($at, 'UTC')->setTimezone(Restaurant::TIMEZONE);
            $days[$local->dayOfWeekIso - 1]++;
            $hours[$local->hour]++;
        }

        return [$days, $hours];
    }
}
