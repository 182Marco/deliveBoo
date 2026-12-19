<?php

namespace App\Demo;

use App\Reviews\RestaurantRating;
use App\User;
use Database\Seeders\CustomerProfilesSeeder;
use Database\Seeders\DemoOwnerHistorySeeder;
use Database\Seeders\Support\CatalogPlan;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Brings an already installed demo to the current shape of the data (foodsy:demo:reshape): the demo restaurateur's group is four restaurants
 * with a daily revenue of 140..420 EUR, the demo customer orders almost every day, the other restaurants keep only the last days.
 * Everything goes through DemoRows (demo rows only, never a person's, never legacy:*), the caller holds the demo lock.
 *
 *   1. restaurants of the group that are not in the plan: their demo orders, reviews, dishes and the restaurants themselves are deleted
 *   2. the kept ones: demo orders and reviews deleted, history written again with the new rules (prices of the menus go up once)
 *   3. the demo customer: demo orders deleted, history written again
 *   4. the orders of the other restaurants outside the window (Pruning::others)
 *   5. the generation horizon goes back to the install day, so the next refresh writes the days after it again with the new rules
 */
final class Reshape
{
    /** @return array<string, int|string|array> what was (or, in a dry run, would be) done */
    public static function run(bool $apply): array
    {
        $owner = User::where('email', config('demo.accounts.restaurateur.email'))->first();
        $mario = User::where('email', config('demo.accounts.customer.email'))->first();
        if (! $owner) {
            throw new \RuntimeException('The demo restaurateur does not exist.');
        }
        [$keep, $drop] = self::plan($owner->id);
        $out = ['keep' => $keep->pluck('name')->all(), 'drop' => $drop->pluck('name')->all()];
        $dropIds = $drop->pluck('id')->all();
        $keepIds = $keep->pluck('id')->all();

        $count = fn (string $table, \Closure $scope) => DemoRows::query($table, $scope)->count();
        $histories = fn (Builder $q) => $q->whereIn('orders.restaurant_id', [...$dropIds, ...$keepIds])->where('orders.demo_key', 'not like', DemoRows::LEGACY_PREFIX.'%');
        $out['orders_removed'] = $count('orders', $histories) + ($mario ? $count('orders', fn (Builder $q) => $q->where('orders.user_id', $mario->id)->where('orders.demo_key', 'not like', DemoRows::LEGACY_PREFIX.'%')->whereNotIn('orders.restaurant_id', [...$dropIds, ...$keepIds])) : 0);
        $out['plates_removed'] = $dropIds ? $count('plates', fn (Builder $q) => $q->whereIn('plates.restaurant_id', $dropIds)) : 0;
        $others = Pruning::others(null, true);
        $out['others_outside_window'] = $others['orders'];
        if (! $apply) {
            return $out;
        }

        $touched = [...$dropIds, ...$keepIds];
        // 1 and 2: the orders of the group (reviews first: a review keeps nothing of a deleted order)
        foreach ([...$dropIds, ...$keepIds] as $id) {
            self::removeOrders(fn (Builder $q) => $q->where('orders.restaurant_id', $id)->where('orders.demo_key', 'not like', DemoRows::LEGACY_PREFIX.'%'));
        }
        // 3: the demo customer
        if ($mario) {
            self::removeOrders(fn (Builder $q) => $q->where('orders.user_id', $mario->id)->where('orders.demo_key', 'not like', DemoRows::LEGACY_PREFIX.'%'));
        }
        if ($dropIds) {
            DemoRows::delete('reviews', fn (Builder $q) => $q->whereIn('reviews.restaurant_id', $dropIds));
            DemoRows::delete('plates', fn (Builder $q) => $q->whereIn('plates.restaurant_id', $dropIds));
            DemoRows::delete('restaurants', fn (Builder $q) => $q->whereIn('restaurants.id', $dropIds));
        }

        // the history again, with the rules of today (both seeders skip what already exists)
        (new DemoOwnerHistorySeeder)->run();
        (new CustomerProfilesSeeder)->run();
        $out['others_removed'] = Pruning::others()['orders'];

        $asOf = DemoState::install()['as_of'] ?? null;
        if ($asOf) {
            DemoState::put(Continuation::HORIZON, $asOf);
        }
        foreach ($keepIds as $id) {
            DB::transaction(fn () => RestaurantRating::refresh($id));
        }
        DatabaseSize::analyze();

        return $out;
    }

    /** @return array{0: \Illuminate\Support\Collection, 1: \Illuminate\Support\Collection} the restaurants of the group to keep and to delete */
    public static function plan(int $ownerId): array
    {
        $rows = DB::table('restaurants')->where('user_id', $ownerId)->orderBy('id')->get(['id', 'name', 'slug', 'demo_key']);
        $planned = collect(CatalogPlan::restaurants())->where('owner', CatalogPlan::ROMITI)->pluck('name')->all();
        $keep = $rows->filter(fn ($r) => in_array($r->name, $planned, true) || str_starts_with((string) $r->demo_key, DemoRows::LEGACY_PREFIX));
        // the historic restaurants have no planned name: they are the ones the plan does not generate (their slugs are in the seeder)
        foreach (['the-garage', 'burger-king', 'mc-donalds'] as $slug) {
            $keep = $keep->merge($rows->where('slug', $slug));
        }
        // a planned name missing here (another naming of the same concept): the lowest id of the same brand takes its place
        foreach ($planned as $name) {
            if ($rows->contains('name', $name)) {
                continue;
            }
            $brand = \Database\Seeders\DemoOwnerHistorySeeder::brand($name);
            $alt = $rows->first(fn ($r) => str_starts_with($r->name, $brand) && ! $keep->contains('id', $r->id));
            if ($alt) {
                $keep->push($alt);
            }
        }
        $keep = $keep->unique('id')->values();

        return [$keep, $rows->reject(fn ($r) => $keep->contains('id', $r->id))->values()];
    }

    private static function removeOrders(\Closure $scope): void
    {
        while (true) {
            $ids = DemoRows::query('orders', $scope)->orderBy('orders.id')->limit(Pruning::CHUNK)->pluck('orders.id')->all();
            if (! $ids) {
                return;
            }
            DB::transaction(function () use ($ids) {
                DemoRows::delete('promotion_redemptions', fn (Builder $q) => $q->whereIn('order_id', $ids));
                DemoRows::delete('reviews', fn (Builder $q) => $q->whereIn('order_id', $ids));
                DemoRows::delete('orders', fn (Builder $q) => $q->whereIn('orders.id', $ids));
            });
        }
    }
}
