<?php

namespace App\Promotions;

use App\Promotion;
use App\Restaurant;
use App\Restaurants\OpeningSchedule;
use App\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The offers shown outside the bag (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §7.1, §7.2): the home section
 * "Deals" (GET /api/deals), the "deal" badge of the restaurant cards and the promotions of the restaurant page. One
 * rule for "an offer the customer can use": live now (dates, limits, budget), valid at the default departure of the
 * place if that is today (Zurich), for everybody or for a segment the logged-in customer is in, uses per customer
 * left. Structured data only: the site writes the label («−20%», «€5 off», «from €8») in the language of the page.
 */
final class Deals
{
    /**
     * the best offer of each restaurant for this customer
     *
     * @param  iterable<Restaurant>  $restaurants
     * @return array<int, array> restaurant id => deal (restaurants without one are missing)
     */
    public static function forRestaurants(iterable $restaurants, ?User $user, ?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now())->utc();
        $restaurants = collect($restaurants)->keyBy('id');
        if ($restaurants->isEmpty()) {
            return [];
        }
        $promotions = Promotion::whereIn('restaurant_id', $restaurants->keys())->liveAt($now)
            ->with('targets.plate:id,price')->orderBy('id')->get()->groupBy('restaurant_id');
        $deals = [];
        foreach ($promotions as $restaurantId => $list) {
            $restaurant = $restaurants[$restaurantId];
            $restaurant->loadMissing('openingHours');
            $best = self::usable($restaurant, $list, $user, $now)->first();
            if ($best !== null) {
                $deals[$restaurantId] = $best;
            }
        }

        return $deals;
    }

    /**
     * the home section: the best offer of every restaurant that takes orders, at most promotions.deals_limit,
     * "for you" first, then valid now, then the larger equivalent percentage, then the best rated, then id
     *
     * @return list<array{restaurant: array, deal: array}>
     */
    public static function home(?User $user, ?CarbonInterface $now = null, ?int $limit = null): array
    {
        $now = CarbonImmutable::instance($now ?? now())->utc();
        $ids = Promotion::liveAt($now)->distinct()->pluck('restaurant_id');
        $restaurants = Restaurant::whereIn('id', $ids)
            ->whereHas('user', fn ($q) => $q->whereNull('banned_at'))
            ->with(['openingHours', 'types:id,name'])->get();
        $deals = self::forRestaurants($restaurants, $user, $now);

        return collect($deals)
            ->map(fn (array $deal, int $id) => ['restaurant' => $restaurants->firstWhere('id', $id), 'deal' => $deal])
            ->sort(fn ($a, $b) => [! $a['deal']['for_you'], ! $a['deal']['now'], -$a['deal']['percent'], -(float) $a['restaurant']->rating_score, $a['restaurant']->id]
                <=> [! $b['deal']['for_you'], ! $b['deal']['now'], -$b['deal']['percent'], -(float) $b['restaurant']->rating_score, $b['restaurant']->id])
            ->take($limit ?? (int) config('promotions.deals_limit', 10))
            ->map(fn ($row) => [
                'restaurant' => [
                    ...$row['restaurant']->only(['id', 'name', 'slug', 'city', 'img', 'price_range']),
                    'average' => $row['restaurant']->rating_avg === null ? null : round((float) $row['restaurant']->rating_avg, 1),
                    'count' => (int) $row['restaurant']->rating_count,
                    'types' => $row['restaurant']->types->pluck('name')->take(2)->values()->all(),
                ],
                'deal' => $row['deal'],
            ])
            ->values()->all();
    }

    /**
     * the promotions of one restaurant page: every promotion live now, with "locked" (reserved to a segment the
     * visitor is not in, or a guest) and "applies" (valid at the departure asked, $servedAt)
     *
     * @return list<array>
     */
    public static function ofRestaurant(Restaurant $restaurant, ?User $user, CarbonImmutable $servedAt, ?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now())->utc();
        $promotions = Promotion::where('restaurant_id', $restaurant->id)->liveAt($now)
            ->with('targets.plate:id,price')->orderBy('id')->get();
        if ($promotions->isEmpty()) {
            return [];
        }
        $customer = self::customerFor($promotions, $user, $restaurant, $now);

        return $promotions
            ->reject(fn (Promotion $p) => $p->max_per_customer !== null && ($customer->used[$p->id] ?? 0) >= $p->max_per_customer)
            ->map(fn (Promotion $p) => [
                ...self::present($p, $now, $servedAt),
                'locked' => ! $customer->belongsTo($p->audience, $p->audience_params),
                'for_you' => $p->audience !== Promotion::ALL && $customer->belongsTo($p->audience, $p->audience_params),
                'applies' => PromotionSchedule::matches($p, $servedAt),
            ])
            ->values()->all();
    }

    /** the customer as the promotions need it: segments only when a promotion has an audience or a limit per customer */
    public static function customerFor(Collection $promotions, ?User $user, Restaurant $restaurant, CarbonImmutable $now): Customer
    {
        $needs = $promotions->contains(fn (Promotion $p) => $p->audience !== Promotion::ALL || $p->max_per_customer !== null);

        return $user !== null && $needs ? Audience::customer($user, $restaurant, $now) : Customer::guest();
    }

    /** the usable promotions of one restaurant for the customer, best first */
    private static function usable(Restaurant $restaurant, Collection $promotions, ?User $user, CarbonImmutable $now): Collection
    {
        $servedAt = OpeningSchedule::servedAt($restaurant, null, $now);
        // a closed place: only an offer valid when it opens today
        if (self::day($servedAt) !== self::day($now)) {
            return collect();
        }
        $customer = self::customerFor($promotions, $user, $restaurant, $now);

        return $promotions
            ->filter(fn (Promotion $p) => PromotionSchedule::matches($p, $servedAt)
                && $customer->belongsTo($p->audience, $p->audience_params)
                && ($p->max_per_customer === null || ($customer->used[$p->id] ?? 0) < $p->max_per_customer))
            ->map(fn (Promotion $p) => [
                ...self::present($p, $now, $servedAt),
                'for_you' => $p->audience !== Promotion::ALL,
                'now' => $servedAt->equalTo($now),
            ])
            ->sort(fn ($a, $b) => [! $a['for_you'], -$a['percent'], $a['id']] <=> [! $b['for_you'], -$b['percent'], $b['id']])
            ->values();
    }

    /** what the site needs to describe a promotion; amounts in euro */
    private static function present(Promotion $p, CarbonImmutable $now, CarbonImmutable $servedAt): array
    {
        $targets = $p->targets;

        return [
            'id' => $p->id,
            'name' => $p->name,
            'kind' => $p->kind,
            'scope' => $p->scope,
            'value' => $p->value,
            'percent' => self::percent($p),
            'audience' => $p->audience,
            'min_subtotal' => $p->min_subtotal,
            'min_items' => $p->min_items,
            'stackable' => $p->stackable,
            'targets' => [
                'plates' => $targets->where('excluded', false)->whereNotNull('plate_id')->pluck('plate_id')->values()->all(),
                'courses' => $targets->where('excluded', false)->whereNotNull('course')->pluck('course')->values()->all(),
                'excluded_plates' => $targets->where('excluded', true)->whereNotNull('plate_id')->pluck('plate_id')->values()->all(),
                'excluded_courses' => $targets->where('excluded', true)->whereNotNull('course')->pluck('course')->values()->all(),
            ],
            // names of the categories in the language of the request (the site bundle has no menu categories)
            'course_names' => $targets->whereNotNull('course')->pluck('course')->unique()
                ->mapWithKeys(fn (string $course) => [$course => __('partner.plates.courses.'.$course)])->all(),
            'starts_at' => $p->starts_at?->utc()->toIso8601ZuluString(),
            'ends_at' => $p->ends_at?->utc()->toIso8601ZuluString(),
            'weekdays' => $p->weekdays,
            'time_from' => $p->time_from === null ? null : substr((string) $p->time_from, 0, 5),
            'time_to' => $p->time_to === null ? null : substr((string) $p->time_to, 0, 5),
            // ends before the end of the local day of the departure
            'ends_today' => $p->ends_at !== null && self::day($p->ends_at->copy()->subSecond()) === self::day($servedAt),
        ];
    }

    /**
     * the discount as a percentage, to rank offers of different kinds: percent = its value; amount off = on the
     * minimum order or, without one, on promotions.deals_reference_subtotal; special price = the best saving among
     * its dishes
     */
    private static function percent(Promotion $p): int
    {
        return (int) round(match ($p->kind) {
            Promotion::PERCENT => $p->value,
            Promotion::AMOUNT_OFF => 100 * $p->value / max(1.0, (float) ($p->min_subtotal ?: config('promotions.deals_reference_subtotal', 30))),
            Promotion::SPECIAL_PRICE => $p->targets->where('excluded', false)->whereNotNull('plate_id')
                ->map(fn ($t) => $t->plate && $t->plate->price > 0 ? 100 * max(0, $t->plate->price - $p->value) / $t->plate->price : 0)->max() ?? 0,
            default => 0,
        });
    }

    private static function day(CarbonInterface $moment): string
    {
        return $moment->copy()->setTimezone(Restaurant::TIMEZONE)->toDateString();
    }
}
