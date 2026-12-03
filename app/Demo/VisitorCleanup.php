<?php

namespace App\Demo;

use App\Reviews\RestaurantRating;
use App\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Removes what visitors of the public demo leave behind after demo_data.visitor_retention_days (90) of inactivity
 * (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §9.14). Runs only on an installed demo instance with
 * DEMO_VISITOR_CLEANUP=true (DemoGuard::VISITORS): on any other database it is never called.
 *
 *   visitor                an account without demo_key, not admin, not one of the demo accounts (config/demo.php)
 *   protected account      demo_key set, a demo account or an admin: never deleted
 *   inactive visitor       created, last login, orders, reviews, restaurants, dishes and promotions all older than the cutoff
 *
 * Deleted: inactive visitors with everything they own; rows without demo_key written with the demo accounts or by
 * guests and older than the cutoff (test orders paid as Mario, dishes or places added as Federico, reviews written
 * as Mario, promotions created as Federico); favourites and carts the demo accounts created after the install and left
 * for longer than the cutoff. Never a row with demo_key, never a promotion with demo redemptions or with redemptions
 * of orders that stay. Order, inside one transaction: promotion redemptions → promotion targets and promotions →
 * reviews → order_plate → orders → favourites and carts →
 * dish pivots and dishes → opening hours, cuisines and restaurants → users and their password reset tokens. Then the
 * ratings of the places and the counters of the promotions that stay are recomputed.
 * Stops without deleting anything above demo_data.visitor_max_users / visitor_max_orders, or when the demo rows
 * look missing (the demo accounts must be marked, and marked users must outnumber the visitors to delete).
 */
final class VisitorCleanup
{
    private const CHUNK = 500;

    /**
     * @return array<string, int> rows deleted (or that a dry run would delete) per table
     *
     * @throws RuntimeException when a limit or the preliminary check stops the cleanup (nothing deleted)
     */
    public static function run(CarbonInterface $now, bool $dryRun = false): array
    {
        $cutoff = CarbonImmutable::instance($now)->utc()->subDays((int) config('demo_data.visitor_retention_days'))->toDateTimeString();
        $installedAt = DemoState::install()['installed_at'] ?? null;
        $installedAt = $installedAt ? CarbonImmutable::parse($installedAt)->utc()->toDateTimeString() : $cutoff;

        $visitors = self::inactiveVisitors($cutoff);
        self::preflight(count($visitors));
        $restaurants = self::restaurants($visitors, $cutoff);
        $orders = self::orders($visitors, $restaurants, $cutoff);
        $plates = self::plates($restaurants, $orders, $cutoff);
        $reviews = self::reviews($visitors, $restaurants, $orders, $cutoff);
        $promotions = self::promotions($restaurants, $orders, $cutoff);
        $redemptions = DB::table('promotion_redemptions')->whereNull('demo_key')
            ->where(fn (Builder $q) => $q->whereIn('order_id', $orders ?: [0])->orWhereIn('promotion_id', $promotions ?: [0]));

        if (count($visitors) > (int) config('demo_data.visitor_max_users') || count($orders) > (int) config('demo_data.visitor_max_orders')) {
            throw new RuntimeException(sprintf('Visitor cleanup stopped: %d accounts and %d orders are above the limits of one run (%d, %d).',
                count($visitors), count($orders), config('demo_data.visitor_max_users'), config('demo_data.visitor_max_orders')));
        }

        $saved = fn (string $table, string $column, array $targets) => DB::table($table)->where(fn (Builder $q) => $q
            ->whereIn('user_id', $visitors ?: [0])
            ->orWhereIn($column, $targets ?: [0])
            ->orWhere(fn (Builder $d) => $d->whereIn('user_id', self::protectedUsers())
                ->where('created_at', '>', $installedAt)->where('created_at', '<', $cutoff)));
        $carts = DB::table('carts')->where(fn (Builder $q) => $q
            ->whereIn('user_id', $visitors ?: [0])
            ->orWhere(fn (Builder $d) => $d->whereIn('user_id', self::protectedUsers())
                ->where('created_at', '>', $installedAt)->where('updated_at', '<', $cutoff)));
        $emails = DB::table('users')->whereIn('id', $visitors ?: [0])->pluck('email')->all();

        $counts = [
            'users' => count($visitors), 'restaurants' => count($restaurants), 'orders' => count($orders),
            'plates' => count($plates), 'reviews' => count($reviews), 'promotions' => count($promotions),
            'promotion_redemptions' => (clone $redemptions)->count(),
            'saved_restaurants' => $saved('saved_restaurants', 'restaurant_id', $restaurants)->count(),
            'saved_plates' => $saved('saved_plates', 'plate_id', $plates)->count(),
            'carts' => (clone $carts)->count(),
        ];
        if ($dryRun) {
            return $counts;
        }

        // ratings move when reviews go: the restaurants that stay are recomputed at the end
        $touched = DB::table('reviews')->whereIn('id', $reviews ?: [0])->whereNotNull('restaurant_id')
            ->distinct()->pluck('restaurant_id')->diff($restaurants)->all();

        // promotions that stay but lose redemptions get their counters recomputed at the end
        $countersOf = (clone $redemptions)->distinct()->pluck('promotion_id')->map(fn ($id) => (int) $id)->diff($promotions)->all();

        DB::transaction(function () use ($visitors, $restaurants, $orders, $plates, $reviews, $promotions, $redemptions, $saved, $carts, $emails) {
            $redemptionIds = (clone $redemptions)->pluck('id')->all();
            self::deleteIn('promotion_redemptions', 'id', $redemptionIds);
            self::deleteIn('promotion_targets', 'promotion_id', $promotions);
            self::deleteIn('promotion_targets', 'plate_id', $plates);
            // deleted for good, soft-deleted ones included (a plain query ignores SoftDeletes)
            self::deleteIn('promotions', 'id', $promotions);
            self::deleteIn('reviews', 'id', $reviews);
            self::deleteIn('order_plate', 'order_id', $orders);
            self::deleteIn('orders', 'id', $orders);
            $saved('saved_restaurants', 'restaurant_id', $restaurants)->delete();
            $saved('saved_plates', 'plate_id', $plates)->delete();
            $cartIds = (clone $carts)->pluck('id')->all();
            self::deleteIn('cart_items', 'cart_id', $cartIds);
            self::deleteIn('carts', 'id', $cartIds);
            self::deleteIn('cart_items', 'plate_id', $plates);
            foreach (['plate_ingredient', 'allergen_plate', 'dietary_tag_plate', 'plate_extras'] as $pivot) {
                self::deleteIn($pivot, 'plate_id', $plates);
            }
            self::deleteIn('plates', 'id', $plates);
            foreach (['opening_hours', 'restaurant_type', 'stats_monthly'] as $child) {
                self::deleteIn($child, 'restaurant_id', $restaurants);
            }
            self::deleteIn('restaurants', 'id', $restaurants);
            foreach (array_chunk($emails, self::CHUNK) as $chunk) {
                DB::table('password_resets')->whereIn('email', $chunk)->delete();
            }
            self::deleteIn('users', 'id', $visitors);
        });

        foreach ($touched as $id) {
            DB::transaction(fn () => RestaurantRating::refresh((int) $id));
        }
        foreach ($countersOf as $id) {
            self::refreshCounters($id);
        }

        return $counts;
    }

    /** accounts that the cleanup never deletes nor treats as visitors */
    private static function protectedUsers(): Builder
    {
        $emails = array_values(array_filter(array_map(fn ($a) => $a['email'] ?? null, (array) config('demo.accounts'))));

        return DB::table('users')->select('id')->where(fn (Builder $q) => $q->whereNotNull('demo_key')
            ->orWhere('role', User::ADMIN)->orWhereIn('email', $emails ?: ['']));
    }

    /** ids of the visitors with no activity since the cutoff */
    private static function inactiveVisitors(string $cutoff): array
    {
        return DB::table('users as u')->whereNotIn('u.id', self::protectedUsers())
            ->where('u.created_at', '<', $cutoff)
            ->where(fn (Builder $q) => $q->whereNull('u.last_login_at')->orWhere('u.last_login_at', '<', $cutoff))
            ->whereNotExists(fn (Builder $q) => $q->from('orders')->whereColumn('orders.user_id', 'u.id')->where('orders.created_at', '>=', $cutoff))
            ->whereNotExists(fn (Builder $q) => $q->from('reviews')->whereColumn('reviews.user_id', 'u.id')
                ->where(fn (Builder $w) => $w->where('reviews.created_at', '>=', $cutoff)->orWhere('reviews.updated_at', '>=', $cutoff)))
            ->whereNotExists(fn (Builder $q) => $q->from('restaurants')->whereColumn('restaurants.user_id', 'u.id')
                ->where(fn (Builder $w) => $w->where('restaurants.updated_at', '>=', $cutoff)->orWhereNotNull('restaurants.demo_key')))
            ->whereNotExists(fn (Builder $q) => $q->from('plates')->join('restaurants', 'restaurants.id', '=', 'plates.restaurant_id')
                ->whereColumn('restaurants.user_id', 'u.id')->where('plates.updated_at', '>=', $cutoff))
            ->whereNotExists(fn (Builder $q) => $q->from('promotions')->join('restaurants', 'restaurants.id', '=', 'promotions.restaurant_id')
                ->whereColumn('restaurants.user_id', 'u.id')->where('promotions.updated_at', '>=', $cutoff))
            ->orderBy('u.id')->pluck('u.id')->map(fn ($id) => (int) $id)->all();
    }

    /** the visitors' restaurants, and places without demo_key opened with a demo account and left since the cutoff */
    private static function restaurants(array $visitors, string $cutoff): array
    {
        return DB::table('restaurants as r')->whereNull('r.demo_key')
            ->where(fn (Builder $q) => $q->whereIn('r.user_id', $visitors ?: [0])
                ->orWhere(fn (Builder $o) => $o->where(fn (Builder $u) => $u->whereNull('r.user_id')->orWhereIn('r.user_id', self::protectedUsers()))
                    ->where('r.created_at', '<', $cutoff)->where('r.updated_at', '<', $cutoff)
                    ->whereNotExists(fn (Builder $e) => $e->from('orders')->whereColumn('orders.restaurant_id', 'r.id')->where('orders.created_at', '>=', $cutoff))
                    ->whereNotExists(fn (Builder $e) => $e->from('plates')->whereColumn('plates.restaurant_id', 'r.id')->where('plates.updated_at', '>=', $cutoff))
                    ->whereNotExists(fn (Builder $e) => $e->from('promotions')->whereColumn('promotions.restaurant_id', 'r.id')->where('promotions.updated_at', '>=', $cutoff))))
            // a place where the simulation sells or runs campaigns is never removed
            ->whereNotExists(fn (Builder $e) => $e->from('orders')->whereColumn('orders.restaurant_id', 'r.id')->whereNotNull('orders.demo_key'))
            ->whereNotExists(fn (Builder $e) => $e->from('plates')->whereColumn('plates.restaurant_id', 'r.id')->whereNotNull('plates.demo_key'))
            ->whereNotExists(fn (Builder $e) => $e->from('promotions')->whereColumn('promotions.restaurant_id', 'r.id')->whereNotNull('promotions.demo_key'))
            ->whereNotExists(fn (Builder $e) => $e->from('promotion_redemptions')->whereColumn('promotion_redemptions.restaurant_id', 'r.id')->whereNotNull('promotion_redemptions.demo_key'))
            ->orderBy('r.id')->pluck('r.id')->map(fn ($id) => (int) $id)->all();
    }

    /** orders without demo_key: of the visitors, of the places that go, of guests and demo accounts before the cutoff */
    private static function orders(array $visitors, array $restaurants, string $cutoff): array
    {
        return DB::table('orders')->whereNull('demo_key')
            ->where(fn (Builder $q) => $q->whereIn('user_id', $visitors ?: [0])
                ->orWhereIn('restaurant_id', $restaurants ?: [0])
                ->orWhere(fn (Builder $o) => $o->where('created_at', '<', $cutoff)
                    ->where(fn (Builder $u) => $u->whereNull('user_id')->orWhereIn('user_id', self::protectedUsers()))))
            ->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * dishes without demo_key of the places that go, and dishes added to other places and untouched since the cutoff;
     * never a dish still on a line of an order that stays (order_plate would lose it by cascade)
     */
    private static function plates(array $restaurants, array $orders, string $cutoff): array
    {
        return DB::table('plates as p')->whereNull('p.demo_key')
            ->where(fn (Builder $q) => $q->whereIn('p.restaurant_id', $restaurants ?: [0])
                ->orWhere(fn (Builder $o) => $o->where('p.created_at', '<', $cutoff)->where('p.updated_at', '<', $cutoff)))
            ->whereNotExists(fn (Builder $e) => $e->from('order_plate as op')->whereColumn('op.plate_id', 'p.id')
                ->whereNotIn('op.order_id', $orders ?: [0]))
            ->orderBy('p.id')->pluck('p.id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * promotions without demo_key (soft-deleted ones too): of the places that go, and promotions created with the demo
     * accounts and untouched since the cutoff; never one with demo redemptions, nor (outside the places that go) one
     * with redemptions of orders that stay: promotion_redemptions.promotion_id restricts the delete
     */
    private static function promotions(array $restaurants, array $orders, string $cutoff): array
    {
        return DB::table('promotions as p')->whereNull('p.demo_key')
            ->where(fn (Builder $q) => $q->whereIn('p.restaurant_id', $restaurants ?: [0])
                ->orWhere(fn (Builder $o) => $o->where('p.created_at', '<', $cutoff)->where('p.updated_at', '<', $cutoff)
                    ->whereNotExists(fn (Builder $e) => $e->from('promotion_redemptions as r')->whereColumn('r.promotion_id', 'p.id')
                        ->whereNotIn('r.order_id', $orders ?: [0]))))
            ->whereNotExists(fn (Builder $e) => $e->from('promotion_redemptions as d')->whereColumn('d.promotion_id', 'p.id')->whereNotNull('d.demo_key'))
            ->orderBy('p.id')->pluck('p.id')->map(fn ($id) => (int) $id)->all();
    }

    /** counters of a promotion that stays, from its paid redemptions (the order flow keeps them under lock) */
    private static function refreshCounters(int $promotionId): void
    {
        $paid = DB::table('promotion_redemptions')->where('promotion_id', $promotionId)->where('status', 'paid');
        DB::table('promotions')->where('id', $promotionId)->update([
            'redemptions_count' => (clone $paid)->count(),
            'discount_total' => round((float) (clone $paid)->sum('discount'), 2),
        ]);
    }

    /** reviews without demo_key: of the visitors, on orders or places that go, of demo accounts before the cutoff */
    private static function reviews(array $visitors, array $restaurants, array $orders, string $cutoff): array
    {
        return DB::table('reviews')->whereNull('demo_key')
            ->where(fn (Builder $q) => $q->whereIn('user_id', $visitors ?: [0])
                ->orWhereIn('order_id', $orders ?: [0])
                ->orWhereIn('restaurant_id', $restaurants ?: [0])
                ->orWhere(fn (Builder $o) => $o->where('created_at', '<', $cutoff)->where('updated_at', '<', $cutoff)
                    ->where(fn (Builder $u) => $u->whereNull('user_id')->orWhereIn('user_id', self::protectedUsers()))))
            ->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * the demo rows must be there: every demo account marked, and more marked users than visitors to delete
     * (a lost demo_key would make the whole simulation look like visitors)
     */
    private static function preflight(int $visitors): void
    {
        $emails = array_values(array_filter(array_map(fn ($a) => $a['email'] ?? null, (array) config('demo.accounts'))));
        $marked = DB::table('users')->whereIn('email', $emails ?: [''])->whereNotNull('demo_key')->count();
        if ($marked < count($emails)) {
            throw new RuntimeException("Visitor cleanup stopped: only {$marked} of ".count($emails).' demo accounts carry a demo_key.');
        }
        $demoUsers = DB::table('users')->whereNotNull('demo_key')->count();
        if ($demoUsers <= $visitors) {
            throw new RuntimeException("Visitor cleanup stopped: {$visitors} visitors to delete but only {$demoUsers} demo users: demo rows look missing.");
        }
    }

    private static function deleteIn(string $table, string $column, array $ids): void
    {
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            DB::table($table)->whereIn($column, $chunk)->delete();
        }
    }
}
