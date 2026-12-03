<?php

namespace App\Promotions;

use App\Promotion;
use App\Restaurant;
use App\Restaurants\OpeningSchedule;
use App\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The price of a bag before the payment (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §2.2, §5): the bag of the
 * server cart (CartService::snapshot, "pricing") and the quote of the local cart (POST /api/cart/quote). Same engine,
 * same served_at rule and same segments as the order, so the bag shows what the payment will charge.
 * The departure chosen in the bag ("at") is only a request: a time the server refuses (closed, past, beyond 7 days,
 * not a date) is ignored and the default departure is used, never an error (rule 1 of §2.2).
 */
final class Pricing
{
    /**
     * @param  list<array{line: string, plate: \App\Plate, quantity: int, unit_price: float}>  $lines  PromotionEngine::line()
     */
    public static function quote(Restaurant $restaurant, array $lines, ?User $user, mixed $at = null, ?CarbonInterface $now = null): Quote
    {
        $now = CarbonImmutable::instance($now ?? now());
        $restaurant->loadMissing('openingHours');
        $promotions = Promotion::where('restaurant_id', $restaurant->id)->where('status', Promotion::ACTIVE)
            ->with('targets')->orderBy('id')->get();
        // no promotion: no segment to read (the bag is asked at every click)
        $customer = $promotions->isEmpty() ? Customer::guest() : Audience::customer($user, $restaurant, $now);

        return PromotionEngine::quote($restaurant, $lines, self::servedAt($restaurant, $at, $now), $customer, $now, $promotions);
    }

    /** the departure the server accepts for the time asked, or the default one */
    public static function servedAt(Restaurant $restaurant, mixed $at, CarbonInterface $now): CarbonImmutable
    {
        $chosen = null;
        if (is_string($at) && $at !== '' && strlen($at) <= 40) {
            try {
                $chosen = CarbonImmutable::parse($at)->toIso8601String();
            } catch (\Throwable) {
                $chosen = null;
            }
        }

        return OpeningSchedule::servedAt($restaurant, $chosen, $now) ?: OpeningSchedule::servedAt($restaurant, null, $now);
    }
}
