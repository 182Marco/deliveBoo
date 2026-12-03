<?php

namespace App\Demo;

use App\Reviews\RestaurantRating;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Removes the demo detail of the frozen months (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §9.12, step 4 of
 * foodsy:demo:maintain). Only months that MonthlyStats verified and froze: their aggregates are final and the
 * analytics read them instead of the detail (App\Analytics\Archive), so removing the detail changes no number.
 *
 * Order inside each block of CHUNK orders, one short transaction each: demo reviews of those orders → their demo
 * promotion redemptions → order_plate → demo orders. Never: rows without demo_key (people's orders and reviews: a review of a person
 * on a pruned order keeps its text, its order_id becomes null), the legacy 2021 orders, users, catalogue,
 * favourites, aggregates. A month is marked pruned_at when no prunable order is left; a run that stops on the
 * time limit continues the same month next time. Ratings of the touched restaurants are recomputed at the end.
 */
final class Pruning
{
    public const CHUNK = 1000;

    /**
     * @param  float|null  $deadline  microtime(true) after which no new block starts
     * @return array{months: int, orders: int, lines: int, reviews: int, redemptions: int, restaurants: int, finished: bool}
     */
    public static function run(?float $deadline = null, bool $dryRun = false): array
    {
        $out = ['months' => 0, 'orders' => 0, 'lines' => 0, 'reviews' => 0, 'redemptions' => 0, 'restaurants' => 0, 'finished' => true];
        $touched = [];
        $months = DB::table(MonthlyStats::TABLE)->where('status', MonthlyStats::FROZEN)->whereNull('pruned_at')
            ->distinct()->orderBy('month')->pluck('month')->all();

        foreach ($months as $month) {
            $from = MonthlyStats::start($month);
            $orders = fn () => DemoRows::prunable('orders', $from->addMonthNoOverflow())
                ->where('orders.created_at', '>=', $from->toDateTimeString());

            if ($dryRun) {
                $ids = $orders()->select('orders.id');
                $out['orders'] += $orders()->count();
                $out['lines'] += DB::table('order_plate')->whereIn('order_id', $ids)->count();
                $out['redemptions'] += DemoRows::query('promotion_redemptions', fn (Builder $q) => $q->whereIn('order_id', $ids))->count();
                $out['reviews'] += DemoRows::query('reviews', fn (Builder $q) => $q->whereIn('order_id', $ids))->count();
                $out['months']++;

                continue;
            }

            while (true) {
                if ($deadline !== null && microtime(true) > $deadline) {
                    $out['finished'] = false;
                    break 2;
                }
                $chunk = $orders()->orderBy('orders.id')->limit(self::CHUNK)->get(['orders.id', 'orders.restaurant_id']);
                if ($chunk->isEmpty()) {
                    DB::table(MonthlyStats::TABLE)->where('month', $month)->update(['pruned_at' => now()->utc()->toDateTimeString()]);
                    $out['months']++;
                    break;
                }
                $ids = $chunk->pluck('id')->all();
                foreach ($chunk->pluck('restaurant_id')->filter()->unique() as $id) {
                    $touched[(int) $id] = true;
                }
                DB::transaction(function () use ($ids, &$out) {
                    $out['reviews'] += DemoRows::delete('reviews', fn (Builder $q) => $q->whereIn('order_id', $ids));
                    // the redemptions of demo orders are demo rows (demo campaigns): they go before their order
                    $out['redemptions'] += DemoRows::delete('promotion_redemptions', fn (Builder $q) => $q->whereIn('order_id', $ids));
                    $out['lines'] += DB::table('order_plate')->whereIn('order_id', $ids)->delete();
                    $out['orders'] += DemoRows::delete('orders', fn (Builder $q) => $q->whereIn('id', $ids));
                });
            }
        }

        // the public average counts the latest visible review of each customer: removed reviews move it
        foreach (array_keys($touched) as $id) {
            DB::transaction(fn () => RestaurantRating::refresh($id));
        }
        $out['restaurants'] = count($touched);

        return $out;
    }
}
