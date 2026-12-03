<?php

namespace Database\Seeders;

use App\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// "Saved" of the demo customer Mario Rossi (.claude/plans/PIANO_PREFERITI.md): the hearts follow his history, so the
// "Saved" page is full and coherent in every demo: the restaurants he orders from most and the dishes
// he orders again. Natural keys only (his email, never ids); idempotent: nothing is written when he
// already has a saved restaurant or plate (a heart removed in the demo is never put back).
class SavedSeeder extends Seeder
{
    public const RESTAURANTS = 4;
    public const PLATES = 6;

    public function run(): void
    {
        $mario = User::where('email', config('demo.accounts.customer.email'))->first();
        if (! $mario || ! $mario->orders()->exists()) {
            return;
        }
        if (DB::table('saved_restaurants')->where('user_id', $mario->id)->exists()
            || DB::table('saved_plates')->where('user_id', $mario->id)->exists()) {
            return;
        }

        $restaurants = DB::table('orders')
            ->where('user_id', $mario->id)
            ->whereNotNull('restaurant_id')
            ->groupBy('restaurant_id')
            ->orderByRaw('count(*) desc')->orderBy('restaurant_id')
            ->limit(self::RESTAURANTS)
            ->pluck('restaurant_id');

        // dishes he ordered again (most portions first), never a deleted one
        $plates = DB::table('order_plate')
            ->join('orders', 'orders.id', '=', 'order_plate.order_id')
            ->join('plates', 'plates.id', '=', 'order_plate.plate_id')
            ->where('orders.user_id', $mario->id)
            ->whereNull('plates.deleted_at')
            ->groupBy('order_plate.plate_id')
            ->orderByRaw('sum(order_plate.quantity) desc')->orderBy('order_plate.plate_id')
            ->limit(self::PLATES)
            ->pluck('order_plate.plate_id');

        // the favourite first on the page: hearts one day apart, newest = most ordered
        $at = fn (int $i) => Carbon::parse(\Database\Seeders\Support\SeedTime::asOf())->subDays($i);
        DB::table('saved_restaurants')->insert($restaurants->values()->map(fn ($id, $i) => [
            'user_id' => $mario->id, 'restaurant_id' => $id, 'created_at' => $at($i), 'updated_at' => $at($i),
        ])->all());
        DB::table('saved_plates')->insert($plates->values()->map(fn ($id, $i) => [
            'user_id' => $mario->id, 'plate_id' => $id, 'created_at' => $at($i), 'updated_at' => $at($i),
        ])->all());
    }
}
