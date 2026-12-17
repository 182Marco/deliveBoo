<?php

namespace App\Promotions;

use App\Order;
use App\Promotion;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The customer segments of a restaurant (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §4): who is new, regular,
 * frequent, occasional, lapsed, a top or a low spender, always PER RESTAURANT and only for logged-in customers
 * (orders.user_id). They count the orders paid and not cancelled. The windows are counted back from now (no fixed
 * date: the demo data keep moving with the real time), the thresholds are in config/promotions.php and a promotion
 * can override them in audience_params. A segment is a filter, not a partition: one customer can be in several.
 */
final class Audience
{
    public function __construct(private ?CarbonInterface $now = null) {}

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->now ?? now())->utc();
    }

    /** the thresholds of a segment: the config defaults with the parameters of the promotion on top */
    public static function params(string $segment, ?array $overrides = null): array
    {
        return array_replace(config("promotions.segments.{$segment}", []), array_intersect_key($overrides ?? [], config("promotions.segments.{$segment}", [])));
    }

    /**
     * What the engine asks for each promotion: is this customer in its segment? The profile of the customer at the
     * restaurant is read once, the spend thresholds only when a spending segment asks for them. A guest is in no segment.
     *
     * @return Closure(Promotion): bool
     */
    public function qualifier(?int $userId, int $restaurantId): Closure
    {
        if ($userId === null) {
            return fn (Promotion $p) => $p->audience === Promotion::ALL;
        }
        $loaded = [];
        $profile = null;

        return function (Promotion $p) use ($userId, $restaurantId, &$profile, &$loaded) {
            if ($p->audience === Promotion::ALL) {
                return true;
            }
            $params = self::params($p->audience, $p->audience_params);
            $need = isset($params['days']) ? (int) $params['days'] : null;
            // a promotion can ask for a window the defaults do not use: the profile is read again with it
            if ($profile === null || ($need !== null && ! in_array($need, $loaded, true))) {
                $loaded = array_values(array_unique([...$loaded, ...$this->windows(), ...($need !== null ? [$need] : [])]));
                $profile = $this->profiles($restaurantId, $userId, $loaded)[$userId] ?? $this->empty($loaded);
            }

            return $this->matches($p->audience, $profile, $params, fn () => $this->spendCutoffs($restaurantId, $params['days'] ?? 180, $params['share'] ?? 0.2));
        };
    }

    /** the segments one customer is in at one restaurant, with the default thresholds (for the examples and the tests) */
    public function segmentsOf(int $userId, int $restaurantId): array
    {
        $profile = $this->profiles($restaurantId, $userId, $this->windows())[$userId] ?? $this->empty($this->windows());

        return array_keys(array_filter(array_fill_keys(array_keys(config('promotions.segments')), true),
            fn ($_, $segment) => $this->matches($segment, $profile, self::params($segment), fn () => $this->spendCutoffs($restaurantId, self::params($segment)['days'] ?? 180, self::params($segment)['share'] ?? 0.2)),
            ARRAY_FILTER_USE_BOTH));
    }

    /**
     * How many customers (with at least one order here) fall in each segment. The audience a restaurateur reaches;
     * `new` has no customers of its own (it is everyone without an order): it is null.
     *
     * @return array<string, int|null>
     */
    public function counts(int $restaurantId, array $overrides = []): array
    {
        $profiles = $this->profiles($restaurantId, null, $this->windows($overrides));
        $counts = [];
        foreach (array_keys(config('promotions.segments')) as $segment) {
            $params = self::params($segment, $overrides[$segment] ?? null);
            $cutoffs = fn () => $this->spendCutoffs($restaurantId, $params['days'] ?? 180, $params['share'] ?? 0.2);
            $counts[$segment] = $segment === 'new' ? null : count(array_filter($profiles, fn ($p) => $this->matches($segment, $p, $params, $cutoffs)));
        }

        return $counts;
    }

    /**
     * Customers of a segment, for the demo and the tests: only the accounts of the demo system (demo_key), never a real
     * customer. The emails of the first $limit by number of orders.
     *
     * @return array<int, string>
     */
    public function examples(int $restaurantId, string $segment, int $limit = 3): array
    {
        $params = self::params($segment);
        $cutoffs = fn () => $this->spendCutoffs($restaurantId, $params['days'] ?? 180, $params['share'] ?? 0.2);
        $profiles = $this->profiles($restaurantId, null, $this->windows());
        if ($segment === 'new') {
            // customers of the platform with no order at this restaurant
            return DB::table('users')->where('role', 'customer')->whereNotNull('demo_key')
                ->whereNotIn('id', array_keys($profiles))->orderBy('id')->limit($limit)->pluck('email')->all();
        }
        $ids = array_keys(array_filter($profiles, fn ($p) => $this->matches($segment, $p, $params, $cutoffs)));
        usort($ids, fn ($a, $b) => $profiles[$b]['orders_total'] <=> $profiles[$a]['orders_total'] ?: $a <=> $b);
        if (! $ids) {
            return [];
        }
        $emails = DB::table('users')->whereIn('id', $ids)->whereNotNull('demo_key')->pluck('email', 'id');

        return array_slice(array_values(array_filter(array_map(fn ($id) => $emails[$id] ?? null, $ids))), 0, $limit);
    }

    /**
     * The spending threshold of a restaurant: customers who spent in the last $days days, sorted; `top` is the least a
     * customer in the top $share spent, `low` the most one in the bottom $share spent. Cached like the analytics.
     *
     * @return array{top: float, low: float}|null  null = nobody spent
     */
    public function spendCutoffs(int $restaurantId, int $days = 180, float $share = 0.2): ?array
    {
        $key = "promotions:spend:{$restaurantId}:{$days}:{$share}";
        $compute = function () use ($restaurantId, $days, $share) {
            $spent = collect($this->profiles($restaurantId, null, [$days]))->map(fn ($p) => $p["spent_{$days}"])->filter(fn ($s) => $s > 0)->sort()->values();
            if ($spent->isEmpty()) {
                return null;
            }
            $n = $spent->count();
            $k = max(1, (int) ceil($n * $share));

            return ['top' => (float) $spent[$n - $k], 'low' => (float) $spent[$k - 1]];
        };

        return Cache::remember($key, (int) config('platform.cache_seconds', 600), $compute);
    }

    /**
     * Is a profile in a segment? Pure: the profile and the thresholds are the input.
     *
     * @param  array<string, mixed>  $profile  see profiles()
     * @param  Closure(): ?array  $cutoffs  the spending thresholds, asked only by the two spending segments
     */
    public function matches(string $segment, array $profile, array $params, Closure $cutoffs): bool
    {
        $total = $profile['orders_total'];
        $age = $profile['last_order_at'] ? $profile['last_order_at']->diffInDays($this->now(), false) : null;

        return match ($segment) {
            'new' => $total === 0,
            'regular' => $total >= $params['orders'] && $age !== null && $age <= $params['last_days'],
            'frequent' => $profile["orders_{$params['days']}"] >= $params['orders'],
            'occasional' => ($n = $profile["orders_{$params['days']}"]) >= $params['min'] && $n <= $params['max'] && $age !== null && $age <= $params['last_days'],
            'lapsed' => $total >= $params['orders'] && $age !== null && $age >= $params['from_days'] && $age <= $params['to_days'],
            'top_spenders' => ($spent = $profile["spent_{$params['days']}"]) > 0 && ($c = $cutoffs()) !== null && $spent >= $c['top'],
            'low_spenders' => ($spent = $profile["spent_{$params['days']}"]) > 0 && ($c = $cutoffs()) !== null && $spent <= $c['low'],
            default => false,
        };
    }

    /**
     * Profile of the customers with at least one order at the restaurant (one aggregate query), by user id:
     * {orders_total, last_order_at, orders_<d>, spent_<d> for every window d}.
     *
     * @param  array<int, int>  $windows  days
     * @return array<int, array<string, mixed>>
     */
    private function profiles(int $restaurantId, ?int $userId, array $windows): array
    {
        $now = $this->now();
        $select = ['user_id', 'count(*) as orders_total', 'max(created_at) as last_order_at'];
        $bindings = [];
        foreach (array_unique($windows) as $d) {
            $select[] = "sum(case when created_at >= ? then 1 else 0 end) as orders_{$d}";
            $select[] = "sum(case when created_at >= ? then price else 0 end) as spent_{$d}";
            $since = $now->subDays($d)->toDateTimeString();
            array_push($bindings, $since, $since);
        }
        $rows = DB::table('orders')->selectRaw(implode(', ', $select), $bindings)
            ->where('restaurant_id', $restaurantId)->whereNotNull('user_id')->where('status', Order::PAID)
            // what the customer did before this moment (the demo prices its past orders one by one)
            ->where('created_at', '<=', $now->toDateTimeString())
            ->where(fn ($q) => $q->whereNull('fulfillment_status')->orWhere('fulfillment_status', '!=', Order::CANCELLED))
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->groupBy('user_id')->get();

        $profiles = [];
        foreach ($rows as $row) {
            $profile = ['orders_total' => (int) $row->orders_total, 'last_order_at' => CarbonImmutable::parse($row->last_order_at, 'UTC')];
            foreach (array_unique($windows) as $d) {
                $profile["orders_{$d}"] = (int) $row->{"orders_{$d}"};
                $profile["spent_{$d}"] = round((float) $row->{"spent_{$d}"}, 2);
            }
            $profiles[(int) $row->user_id] = $profile;
        }

        return $profiles;
    }

    // a customer with no order here
    private function empty(array $windows): array
    {
        $profile = ['orders_total' => 0, 'last_order_at' => null];
        foreach (array_unique($windows) as $d) {
            $profile["orders_{$d}"] = 0;
            $profile["spent_{$d}"] = 0.0;
        }

        return $profile;
    }

    // every `days` window the configured segments (and the overrides of the promotions) look at
    private function windows(array $overrides = []): array
    {
        $days = [];
        foreach (array_keys(config('promotions.segments')) as $segment) {
            $params = self::params($segment, $overrides[$segment] ?? null);
            if (isset($params['days'])) {
                $days[] = (int) $params['days'];
            }
        }

        return array_values(array_unique($days));
    }
}
