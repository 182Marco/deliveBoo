<?php

namespace App\Promotions;

use App\Plates\PlateOptions;
use App\Promotion;
use App\PromotionRedemption;
use App\Restaurant;
use App\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Prices a bag of one restaurant for one customer at one departure time: loads what the engine needs (the live
 * promotions with their targets, the segments of the customer, what the customer already used) and asks
 * PromotionEngine. The bag, the offers and the order all go through here, so they give the same total
 * (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §2).
 */
final class Pricing
{
    public function __construct(private PromotionEngine $engine = new PromotionEngine) {}

    /**
     * @param  array<int|string, array{plate: \App\Plate, options: PlateOptions, quantity: int}>  $lines
     * @param  Collection<int, Promotion>|null  $promotions  the promotions to use (the order passes the ones it has locked)
     */
    public function quote(Restaurant $restaurant, array $lines, ?User $customer, CarbonImmutable $servedAt, ?CarbonImmutable $now = null, ?Collection $promotions = null, ?string $email = null): Quote
    {
        $customer = $customer?->hasRole(User::CUSTOMER) ? $customer : null;
        $promotions ??= self::livePromotions($restaurant->id, $servedAt, $now);

        $engineLines = [];
        foreach (array_values($lines) as $i => $line) {
            $engineLines[] = [
                'line' => (string) $i, 'plate_id' => $line['plate']->id, 'course' => $line['plate']->course,
                'base' => (float) $line['plate']->price, 'extras' => $line['options']->surcharge(), 'quantity' => $line['quantity'],
            ];
        }

        return $this->engine->quote(
            $promotions, $engineLines, $servedAt,
            (new Audience($now))->qualifier($customer?->id, $restaurant->id),
            self::usedBy($promotions, $customer?->id, $email), $now,
        );
    }

    /**
     * The active promotions that may apply: not ended before the earlier of now and the departure (a promotion that
     * ends before a later departure is kept to be explained by a hint), already started at the departure, with room in
     * its limits and budget. The weekdays, the slot and the segment are the engine's job.
     */
    public static function livePromotions(int $restaurantId, CarbonImmutable $servedAt, ?CarbonImmutable $now = null): Collection
    {
        $from = $now && $now < $servedAt ? $now : $servedAt;

        return Promotion::query()->active()->where('restaurant_id', $restaurantId)
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $servedAt))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $from))
            ->where(fn ($q) => $q->whereNull('max_redemptions')->orWhereColumn('redemptions_count', '<', 'max_redemptions'))
            ->where(fn ($q) => $q->whereNull('budget')->orWhereColumn('discount_total', '<', 'budget'))
            ->with('targets')->orderBy('id')->get();
    }

    /**
     * Paid and pending redemptions of this customer (account, or the email of a guest) per promotion: the limit per customer.
     *
     * @return array<int, int>
     */
    public static function usedBy(Collection $promotions, ?int $userId, ?string $email): array
    {
        $limited = $promotions->filter(fn (Promotion $p) => $p->max_per_customer !== null)->pluck('id');
        if ($limited->isEmpty() || ($userId === null && $email === null)) {
            return [];
        }

        return PromotionRedemption::query()->whereIn('promotion_id', $limited)
            ->where(fn ($q) => $userId !== null ? $q->where('user_id', $userId) : $q->where('customer_email', $email))
            ->selectRaw('promotion_id, count(*) as n')->groupBy('promotion_id')->pluck('n', 'promotion_id')
            ->map(fn ($n) => (int) $n)->all();
    }
}
