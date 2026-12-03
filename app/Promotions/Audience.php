<?php

namespace App\Promotions;

use App\Order;
use App\Restaurant;
use App\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The customer segments of a restaurant (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §4): the only place where
 * "regular", "lapsed", "top spenders"… are defined. Per restaurant and only for logged-in customers (orders.user_id),
 * on the paid orders not cancelled up to now: a profile {orders, last, in[window], spent[window]} from one aggregated
 * query, then the rules of config/promotions.php (a promotion may override them in audience_params). The spending
 * bands are relative to the customers of the place (percentiles), never a fixed amount. Segments are filters, not a
 * partition. The restaurateur only ever sees counts (reach); the example accounts are for the command line only.
 */
final class Audience
{
    public const SEGMENTS = ['new', 'regular', 'frequent', 'occasional', 'lapsed', 'top_spenders', 'low_spenders'];

    private const SPENDING = ['top_spenders', 'low_spenders'];

    /** the rules of a segment: the defaults of config/promotions.php with the overrides of a promotion (known keys only) */
    public static function params(string $segment, ?array $overrides = null): array
    {
        $params = config("promotions.segments.{$segment}");
        if (! in_array($segment, self::SEGMENTS, true) || ! is_array($params)) {
            throw new \InvalidArgumentException("Unknown segment {$segment}");
        }
        foreach ($params as $key => $default) {
            if (isset($overrides[$key]) && is_numeric($overrides[$key])) {
                $params[$key] = max(0, (int) $overrides[$key]);
            }
        }

        return $params;
    }

    /** the segments a logged-in customer belongs to at this restaurant, with the paid redemptions of its promotions */
    public static function customer(?User $user, Restaurant|int $restaurant, ?CarbonInterface $now = null): Customer
    {
        if ($user === null || $user->role !== User::CUSTOMER || $user->isBanned()) {
            return Customer::guest();
        }
        $restaurantId = $restaurant instanceof Restaurant ? $restaurant->id : $restaurant;
        $now = CarbonImmutable::instance($now ?? now());
        $defaults = array_map(fn ($segment) => self::params($segment), array_combine(self::SEGMENTS, self::SEGMENTS));
        // the profile of the customer, read once with the windows of the defaults and again only for an override
        // that needs another window
        $read = [];
        $profile = function (array $params) use (&$read, $restaurantId, $user, $now) {
            $need = isset($params['window_days']) ? [(int) $params['window_days']] : [];
            foreach ($read as [$windows, $found]) {
                if (array_diff($need, $windows) === []) {
                    return $found;
                }
            }
            $found = self::profiles($restaurantId, $now, $need, $user->id)[$user->id] ?? null;
            $read[] = [$need, $found];

            return $found;
        };
        $windows = self::windows($defaults);
        $read[] = [$windows, self::profiles($restaurantId, $now, $windows, $user->id)[$user->id] ?? null];
        $belongs = fn (string $segment, array $params) => self::matches($segment, $profile($params), $params, $now,
            in_array($segment, self::SPENDING, true) ? self::spendCutoff($restaurantId, $segment, $params, $now) : null);

        $segments = array_values(array_filter(self::SEGMENTS, fn ($segment) => $belongs($segment, $defaults[$segment])));
        $used = DB::table('promotion_redemptions')
            ->where('user_id', $user->id)->where('restaurant_id', $restaurantId)->where('status', \App\PromotionRedemption::PAID)
            ->groupBy('promotion_id')->selectRaw('promotion_id, COUNT(*) AS used')
            ->pluck('used', 'promotion_id')->map(fn ($n) => (int) $n)->all();

        return new Customer($segments, $used,
            fn (string $segment, array $overrides) => $belongs($segment, self::params($segment, $overrides)));
    }

    /**
     * the profiles of the customers of a restaurant (or of one of them), from one aggregated query: total paid orders,
     * timestamp of the last one, orders and spending (cents) in each window of days before now
     *
     * @param  list<int>  $windows
     * @return array<int, array{orders: int, last: int, in: array<int, int>, spent: array<int, int>}>
     */
    public static function profiles(int $restaurantId, CarbonInterface $now, array $windows, ?int $userId = null): array
    {
        $at = fn (int $days) => CarbonImmutable::instance($now)->utc()->subDays($days)->format('Y-m-d H:i:s');
        $query = DB::table('orders')
            ->join('users', 'users.id', '=', 'orders.user_id')
            ->where('orders.restaurant_id', $restaurantId)
            ->where('orders.status', Order::PAID)
            ->where(fn ($q) => $q->whereNull('orders.fulfillment_status')->orWhere('orders.fulfillment_status', '<>', Order::CANCELLED))
            ->where('orders.created_at', '<=', CarbonImmutable::instance($now)->utc()->format('Y-m-d H:i:s'))
            ->where('users.role', User::CUSTOMER)
            ->whereNull('users.banned_at')
            ->when($userId !== null, fn ($q) => $q->where('orders.user_id', $userId))
            ->groupBy('orders.user_id')
            ->selectRaw('orders.user_id AS user_id, COUNT(*) AS orders, MAX(orders.created_at) AS last');
        foreach ($windows as $days) {
            $query->selectRaw("SUM(CASE WHEN orders.created_at >= ? THEN 1 ELSE 0 END) AS in_{$days}", [$at($days)])
                ->selectRaw("SUM(CASE WHEN orders.created_at >= ? THEN ROUND(orders.price * 100) ELSE 0 END) AS spent_{$days}", [$at($days)]);
        }

        $profiles = [];
        foreach ($query->get() as $row) {
            $profile = ['orders' => (int) $row->orders, 'last' => CarbonImmutable::parse($row->last, 'UTC')->getTimestamp(), 'in' => [], 'spent' => []];
            foreach ($windows as $days) {
                $profile['in'][$days] = (int) $row->{"in_{$days}"};
                $profile['spent'][$days] = (int) $row->{"spent_{$days}"};
            }
            $profiles[(int) $row->user_id] = $profile;
        }

        return $profiles;
    }

    /**
     * whether a profile (null = no paid order at this place) is in a segment; $cutoff = the spending threshold in
     * cents of top_spenders / low_spenders (null = nobody spent anything: nobody is in those bands)
     */
    public static function matches(string $segment, ?array $profile, array $params, CarbonInterface $now, ?int $cutoff = null): bool
    {
        if ($segment === 'new') {
            return $profile === null || $profile['orders'] === 0;
        }
        if ($profile === null || $profile['orders'] === 0) {
            return false;
        }
        $days = ($now->getTimestamp() - $profile['last']) / 86400;
        $in = fn () => $profile['in'][$params['window_days']] ?? 0;
        $spent = fn () => $profile['spent'][$params['window_days']] ?? 0;

        return match ($segment) {
            'regular' => $profile['orders'] >= $params['min_orders'] && $days <= $params['last_within_days'],
            'frequent' => $in() >= $params['min_orders'],
            'occasional' => $in() >= $params['min_orders'] && $in() <= $params['max_orders'] && $days <= $params['last_within_days'],
            'lapsed' => $profile['orders'] >= $params['min_orders'] && $days > $params['after_days'] && $days <= $params['before_days'],
            'top_spenders' => $cutoff !== null && $spent() > 0 && $spent() >= $cutoff,
            'low_spenders' => $cutoff !== null && $spent() > 0 && $spent() <= $cutoff,
            default => throw new \InvalidArgumentException("Unknown segment {$segment}"),
        };
    }

    /**
     * the spending (cents, last window_days) that marks the top share (top_spenders: spent ≥ cutoff) or the bottom
     * share (low_spenders: spent ≤ cutoff) of the customers who spent something at this place; null = nobody did.
     * The sorted spendings are cached like the analytics (platform.cache_seconds), per hour of "now".
     */
    public static function spendCutoff(int $restaurantId, string $segment, array $params, CarbonInterface $now): ?int
    {
        $window = (int) $params['window_days'];
        $spent = Cache::remember(
            "promotions:spend:r{$restaurantId}:w{$window}:".CarbonImmutable::instance($now)->utc()->format('Y-m-d\TH'),
            (int) config('platform.cache_seconds', 600),
            function () use ($restaurantId, $window, $now) {
                $values = array_values(array_filter(array_map(fn ($p) => $p['spent'][$window], self::profiles($restaurantId, $now, [$window]))));
                sort($values);

                return $values;
            });
        if ($spent === []) {
            return null;
        }
        $rank = max(1, (int) ceil(count($spent) * min(100, max(1, (int) $params['share'])) / 100));

        return $segment === 'top_spenders' ? $spent[count($spent) - $rank] : $spent[$rank - 1];
    }

    /**
     * every segment of a restaurant: how many customers (count) and which ones (ids, ascending, at most $limit; null =
     * all of them; with $seededOnly only the synthetic accounts of the demo data, which share the seeding password:
     * never a visitor's nor a demo login of config/demo.php). "new" = active customer
     * accounts without a paid order here. Counts only for the restaurateur.
     *
     * @param  array<string, array>  $overrides  segment => audience_params
     * @return array<string, array{count: int, ids: list<int>, cutoff: ?int}>
     */
    public static function members(int $restaurantId, ?CarbonInterface $now = null, array $overrides = [], ?int $limit = null, bool $seededOnly = false): array
    {
        $now = CarbonImmutable::instance($now ?? now());
        $params = [];
        foreach (self::SEGMENTS as $segment) {
            $params[$segment] = self::params($segment, $overrides[$segment] ?? null);
        }
        $profiles = self::profiles($restaurantId, $now, self::windows($params));
        ksort($profiles);
        $listed = $seededOnly
            ? array_flip(self::seeded(DB::table('users')->whereIn('id', array_keys($profiles)))->pluck('id')->map(fn ($id) => (int) $id)->all())
            : null;

        $result = [];
        foreach (self::SEGMENTS as $segment) {
            if ($segment === 'new') {
                $customers = DB::table('users')->where('role', User::CUSTOMER)->whereNull('banned_at');
                $without = (clone $customers)->whereNotIn('id', array_keys($profiles))->when($seededOnly, fn ($q) => self::seeded($q));
                $result['new'] = [
                    'count' => $customers->count() - count($profiles),
                    'ids' => $limit === 0 ? [] : $without->orderBy('id')->when($limit !== null, fn ($q) => $q->limit($limit))->pluck('id')->map(fn ($id) => (int) $id)->all(),
                    'cutoff' => null,
                ];

                continue;
            }
            $cutoff = in_array($segment, self::SPENDING, true) ? self::spendCutoff($restaurantId, $segment, $params[$segment], $now) : null;
            $ids = array_keys(array_filter($profiles, fn ($profile) => self::matches($segment, $profile, $params[$segment], $now, $cutoff)));
            $shown = $listed === null ? $ids : array_values(array_filter($ids, fn ($id) => isset($listed[$id])));
            $result[$segment] = ['count' => count($ids), 'ids' => $limit === null ? $shown : array_slice($shown, 0, $limit), 'cutoff' => $cutoff];
        }

        return $result;
    }

    /** customers in every segment of a restaurant (the estimate of the partner form): numbers only */
    public static function reach(int $restaurantId, ?CarbonInterface $now = null, array $overrides = []): array
    {
        return array_map(fn ($segment) => $segment['count'], self::members($restaurantId, $now, $overrides, 0));
    }

    private static function seeded($query)
    {
        return $query->whereNotNull('demo_key')->whereNotIn('email', User::demoEmails());
    }

    /**
     * the windows of days a set of rules reads (window_days)
     *
     * @param  iterable<array>  $params
     * @return list<int>
     */
    private static function windows(iterable $params): array
    {
        $windows = [];
        foreach ($params as $rules) {
            if (isset($rules['window_days'])) {
                $windows[(int) $rules['window_days']] = true;
            }
        }
        $windows = array_keys($windows);
        sort($windows);

        return $windows;
    }
}
