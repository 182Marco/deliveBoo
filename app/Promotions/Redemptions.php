<?php

namespace App\Promotions;

use App\Order;
use App\Promotion;
use App\PromotionRedemption;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The redemptions of the promotions in the order flow (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §2.4), the
 * only writer of promotion_redemptions and of the counters of the promotions outside the demo-data system:
 *   - locked(): the active promotions of a restaurant under lockForUpdate, with the pending reservations of the last
 *     promotions.pending_hold_minutes added in memory to their counters, so two payments never share the last use or
 *     the last euro of a budget; a pending older than that (payment interrupted, order left pending) no longer holds;
 *   - reserve(): one pending redemption per applied promotion, in the transaction that creates the order;
 *   - confirm(): after the charge, pending → paid, first_order, counters incremented (the counters count paid only);
 *   - release(): payment declined, the reservations are deleted.
 * The uses per customer (max_per_customer) count the account or, for a guest, the email (usedBy()).
 */
final class Redemptions
{
    /**
     * the active promotions of a restaurant, locked, with their targets and the held reservations in the counters
     * (in memory only: these models are never saved)
     *
     * @return Collection<int, Promotion>
     */
    public static function locked(int $restaurantId, CarbonInterface $now): Collection
    {
        $promotions = Promotion::where('restaurant_id', $restaurantId)->where('status', Promotion::ACTIVE)
            ->orderBy('id')->lockForUpdate()->get()->load('targets');
        if ($promotions->isEmpty()) {
            return $promotions;
        }
        $held = self::held()->whereIn('promotion_id', $promotions->modelKeys())->where('created_at', '>=', self::holdFrom($now))
            ->groupBy('promotion_id')->selectRaw('promotion_id, COUNT(*) AS n, SUM(discount) AS amount')->get()->keyBy('promotion_id');
        foreach ($promotions as $promotion) {
            if ($row = $held->get($promotion->id)) {
                $promotion->redemptions_count += (int) $row->n;
                $promotion->discount_total = round($promotion->discount_total + (float) $row->amount, 2);
            }
        }

        return $promotions;
    }

    /**
     * uses of every promotion of a restaurant by one customer: paid, plus pending still held; by account and, when
     * given, by email (a guest is recognised by the email of the order, lower case)
     *
     * @return array<int, int> promotion id => uses
     */
    public static function usedBy(int $restaurantId, ?int $userId, ?string $email, CarbonInterface $now): array
    {
        $email = $email !== null ? strtolower(trim($email)) : null;
        if ($userId === null && ($email === null || $email === '')) {
            return [];
        }

        return DB::table('promotion_redemptions')
            ->where('restaurant_id', $restaurantId)
            ->where(fn ($q) => $q->when($userId !== null, fn ($q) => $q->orWhere('user_id', $userId))
                ->when($email !== null && $email !== '', fn ($q) => $q->orWhere('customer_email', $email)))
            ->where(fn ($q) => $q->where('status', PromotionRedemption::PAID)
                ->orWhere(fn ($q) => $q->where('status', PromotionRedemption::PENDING)->where('created_at', '>=', self::holdFrom($now))))
            ->groupBy('promotion_id')->selectRaw('promotion_id, COUNT(*) AS used')
            ->pluck('used', 'promotion_id')->map(fn ($n) => (int) $n)->all();
    }

    /** one pending redemption per promotion applied by the quote, written with the order */
    public static function reserve(Order $order, Quote $quote): void
    {
        $now = now();
        foreach ($quote->applied as $applied) {
            DB::table('promotion_redemptions')->insert([
                'promotion_id' => $applied['id'], 'order_id' => $order->id, 'restaurant_id' => $order->restaurant_id,
                'user_id' => $order->user_id, 'customer_email' => strtolower(trim((string) $order->customer_email)),
                'discount' => round($applied['amount'] / 100, 2), 'eligible_subtotal' => round($applied['eligible'] / 100, 2),
                'first_order' => false, 'served_at' => $quote->servedAt->utc()->format('Y-m-d H:i:s'),
                'status' => PromotionRedemption::PENDING, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    /** the order is paid: its redemptions become paid and count in the promotions (under lock) */
    public static function confirm(Order $order): void
    {
        DB::transaction(function () use ($order) {
            $pending = PromotionRedemption::where('order_id', $order->id)->where('status', PromotionRedemption::PENDING)->get();
            if ($pending->isEmpty()) {
                return;
            }
            Promotion::withTrashed()->whereIn('id', $pending->pluck('promotion_id'))->lockForUpdate()->get();
            // the first paid order of this customer (account or email, any case) at this place: costly to rebuild later
            $first = ! Order::paid()->where('restaurant_id', $order->restaurant_id)->whereKeyNot($order->id)
                ->where(fn ($q) => $q->whereRaw('LOWER(customer_email) = ?', [strtolower(trim((string) $order->customer_email))])
                    ->when($order->user_id !== null, fn ($q) => $q->orWhere('user_id', $order->user_id)))
                ->exists();
            foreach ($pending as $redemption) {
                DB::table('promotion_redemptions')->where('id', $redemption->id)
                    ->update(['status' => PromotionRedemption::PAID, 'first_order' => $first, 'updated_at' => now()]);
                DB::table('promotions')->where('id', $redemption->promotion_id)->update([
                    'redemptions_count' => DB::raw('redemptions_count + 1'),
                    'discount_total' => DB::raw('discount_total + '.sprintf('%.2f', $redemption->discount)),
                ]);
            }
        });
    }

    /** the payment failed: the reservations of the order are deleted */
    public static function release(Order $order): void
    {
        DB::table('promotion_redemptions')->where('order_id', $order->id)->where('status', PromotionRedemption::PENDING)->delete();
    }

    private static function held()
    {
        return DB::table('promotion_redemptions')->where('status', PromotionRedemption::PENDING);
    }

    private static function holdFrom(CarbonInterface $now): string
    {
        return $now->copy()->utc()->subMinutes((int) config('promotions.pending_hold_minutes', 15))->format('Y-m-d H:i:s');
    }
}
