<?php

namespace App\Promotions;

use App\Promotion;
use App\Restaurant;
use App\Restaurants\OpeningSchedule;
use App\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The promotions as the site shows them before the bag (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §5, §7): the
 * offers of the home, the `deal` of a restaurant card and the promotions of a restaurant page. Everything is read on the
 * default departure of each restaurant (now, or its next opening; a chosen `at` for the page of one restaurant) with the
 * same calendar and segment rules as the engine, so what is announced is what the bag will give. Nothing here writes.
 */
final class Deals
{
    public function __construct(private ?CarbonImmutable $now = null) {}

    private function now(): CarbonImmutable
    {
        return $this->now ?? CarbonImmutable::now();
    }

    /** the short label of the badge: «-20%», «-€5.00» or the special price «€9.50» */
    public static function label(Promotion $p): string
    {
        $value = (float) $p->value;
        $number = fmod($value, 1.0) === 0.0 ? (string) (int) $value : number_format($value, 2, '.', '');

        return match ($p->kind) {
            Promotion::PERCENT => '-' . $number . '%',
            Promotion::AMOUNT_OFF => '-€' . number_format($value, 2, '.', ''),
            default => '€' . number_format($value, 2, '.', ''),
        };
    }

    /**
     * Every promotion of the restaurants that is valid on their departure time, with whether the customer is out of its
     * audience (locked) and in it with a segment (for_you).
     *
     * @param  iterable<int>  $restaurantIds
     * @return list<array{promotion: Promotion, restaurant: Restaurant, served_at: CarbonImmutable, locked: bool}>
     */
    public function candidates(iterable $restaurantIds, ?User $customer, ?string $at = null): array
    {
        $customer = $customer?->hasRole(User::CUSTOMER) ? $customer : null;
        $now = $this->now();
        $promotions = Promotion::query()->active()->whereIn('restaurant_id', collect($restaurantIds)->all())
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->where(fn ($q) => $q->whereNull('max_redemptions')->orWhereColumn('redemptions_count', '<', 'max_redemptions'))
            ->where(fn ($q) => $q->whereNull('budget')->orWhereColumn('discount_total', '<', 'budget'))
            ->with(['restaurant.openingHours', 'targets'])->orderBy('id')->get();

        $served = [];
        $qualifiers = [];
        $out = [];
        foreach ($promotions as $promotion) {
            $restaurant = $promotion->restaurant;
            $at_ = $served[$restaurant->id] ??= OpeningSchedule::of($restaurant)->servedAt($at, $now);
            if (! PromotionSchedule::isWithin($promotion, $at_)) {
                continue;
            }
            $qualify = $qualifiers[$restaurant->id] ??= (new Audience($now))->qualifier($customer?->id, $restaurant->id);
            $out[] = ['promotion' => $promotion, 'restaurant' => $restaurant, 'served_at' => $at_, 'locked' => ! $qualify($promotion)];
        }

        return $out;
    }

    /** what the site needs of a promotion; no names or amounts of other people, only the rules and the calendar */
    public function shape(array $candidate): array
    {
        /** @var Promotion $p */
        $p = $candidate['promotion'];

        return [
            'id' => $p->id,
            'name' => $p->name,
            'label' => self::label($p),
            // the sentence of the partner hub, in the language of the request
            'summary' => PromotionSummary::sentence($p),
            'kind' => $p->kind,
            'scope' => $p->scope,
            'value' => $p->value,
            'audience' => $p->audience,
            'min_subtotal' => $p->min_subtotal,
            'min_items' => $p->min_items,
            'starts_at' => $p->starts_at?->utc()->toIso8601ZuluString(),
            'ends_at' => $p->ends_at?->utc()->toIso8601ZuluString(),
            'weekdays' => (int) ($p->weekdays ?? Promotion::EVERY_DAY),
            'time_from' => $p->time_from,
            'time_to' => $p->time_to,
            'locked' => $candidate['locked'],
            'for_you' => $p->audience !== Promotion::ALL && ! $candidate['locked'],
            'valid_now' => $candidate['served_at']->lte($this->now()->addMinute()),
            'served_at' => $candidate['served_at']->utc()->toIso8601ZuluString(),
        ];
    }

    /** the best offer of each restaurant for this customer (never a locked one), keyed by restaurant id */
    public function best(iterable $restaurantIds, ?User $customer): array
    {
        $best = [];
        foreach ($this->ranked($this->candidates($restaurantIds, $customer)) as $candidate) {
            $best[$candidate['restaurant']->id] ??= $this->shape($candidate);
        }

        return $best;
    }

    /**
     * The home «Offers»: the best offer of each restaurant, at most $limit. Order: for the customer first, valid now, the
     * bigger percentage, the better restaurant score, then the id.
     *
     * @return list<array{restaurant: array, deal: array}>
     */
    public function home(?User $customer, int $limit): array
    {
        $ids = Promotion::query()->active()->distinct()->pluck('restaurant_id');
        $seen = [];
        $out = [];
        foreach ($this->ranked($this->candidates($ids, $customer)) as $candidate) {
            $restaurant = $candidate['restaurant'];
            if (isset($seen[$restaurant->id])) {
                continue;
            }
            $seen[$restaurant->id] = true;
            $out[] = ['restaurant' => $restaurant->only(['id', 'name', 'slug', 'city', 'img', 'price_range', 'rating_avg', 'rating_count']), 'deal' => $this->shape($candidate), 'score' => (float) $restaurant->rating_score];
        }
        usort($out, fn ($a, $b) => [! $a['deal']['for_you'], ! $a['deal']['valid_now'], -($a['deal']['kind'] === Promotion::PERCENT ? $a['deal']['value'] : 0), -$a['score'], $a['deal']['id']]
            <=> [! $b['deal']['for_you'], ! $b['deal']['valid_now'], -($b['deal']['kind'] === Promotion::PERCENT ? $b['deal']['value'] : 0), -$b['score'], $b['deal']['id']]);

        return array_map(fn ($row) => ['restaurant' => $row['restaurant'], 'deal' => $row['deal']], array_slice($out, 0, $limit));
    }

    /**
     * The promotions of one restaurant page, locked ones included (the page says «Log in to unlock»).
     *
     * @return array{promotions: list<array>, models: Collection<int, Promotion>, served_at: CarbonImmutable}
     */
    public function forRestaurant(Restaurant $restaurant, ?User $customer, ?string $at = null): array
    {
        $candidates = $this->candidates([$restaurant->id], $customer, $at);

        return [
            'promotions' => array_map(fn ($c) => $this->shape($c), $this->ranked($candidates, withLocked: true)),
            'models' => collect(array_column($candidates, 'promotion')),
            'served_at' => $candidates[0]['served_at'] ?? OpeningSchedule::of($restaurant)->servedAt($at, $this->now()),
        ];
    }

    // usable first (a locked offer is dropped unless asked), then for the customer, valid now, bigger percentage, id
    private function ranked(array $candidates, bool $withLocked = false): array
    {
        $candidates = array_values(array_filter($candidates, fn ($c) => $withLocked || ! $c['locked']));
        usort($candidates, function ($a, $b) {
            $key = fn ($c) => [
                $c['locked'], $c['promotion']->audience === Promotion::ALL, ! $c['served_at']->lte($this->now()->addMinute()),
                -($c['promotion']->kind === Promotion::PERCENT ? $c['promotion']->value : 0), $c['promotion']->id,
            ];

            return $key($a) <=> $key($b);
        });

        return $candidates;
    }
}
