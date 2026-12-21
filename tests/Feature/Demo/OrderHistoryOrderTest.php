<?php

namespace Tests\Feature\Demo;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Demo\Concerns\DemoSnapshots;
use Tests\TestCase;

// The generated order history must not depend on the PHYSICAL order of the rows. PostgreSQL returns the rows of a query without
// ORDER BY in heap order, which changes whenever a table is updated, vacuumed or refilled; the seeders pick plates by position
// with a seeded RNG, so an unordered read gave a different (but valid-looking) history on the same seed (CI: DemoInstallTest,
// order_value 20838.9 / 20843.4 / 20844.4). MySQL (primary key) and SQLite (rowid) happen to return id order, so only PostgreSQL shows it.
class OrderHistoryOrderTest extends TestCase
{
    use DemoSnapshots, RefreshDatabase;

    private const BEFORE_ORDERS = ['AllergensSeeder', 'DietaryTagsSeeder', 'IngredientsSeeder', 'UsersTableSeeder', 'TypesTableSeeder',
        'RestaurantsTableSeeder', 'LegacyRestaurantDetailsSeeder', 'PlatesTableSeeder', 'LegacyPlateDetailsSeeder',
        'DemoAccountsSeeder', 'OwnersSeeder', 'CatalogRestaurantsSeeder', 'MenusSeeder', 'PlateExtrasSeeder'];

    /** every marked order by its natural key: price, restaurant and dishes (names, not ids: ids differ after a reseed) */
    private function history(): array
    {
        $lines = [];
        foreach (DB::table('order_plate as op')->join('plates as p', 'p.id', '=', 'op.plate_id')->join('orders as o', 'o.id', '=', 'op.order_id')
            ->whereNotNull('o.demo_key')->orderBy('o.demo_key')->orderBy('p.name')
            ->get(['o.demo_key as k', 'p.name', 'op.quantity', 'op.unit_price']) as $l) {
            $lines[$l->k][] = "{$l->name}x{$l->quantity}@{$l->unit_price}";
        }
        $out = [];
        foreach (DB::table('orders as o')->join('restaurants as r', 'r.id', '=', 'o.restaurant_id')->whereNotNull('o.demo_key')
            ->orderBy('o.demo_key')->get(['o.demo_key as k', 'o.price', 'r.name']) as $o) {
            $out[$o->k] = "{$o->name}|{$o->price}|".implode(',', $lines[$o->k] ?? []);
        }

        return $out;
    }

    /** a full-table rewrite in reverse id order: on PostgreSQL every row gets a new version and the heap order becomes the reverse */
    private function scramblePhysicalOrder(string $table): void
    {
        foreach (DB::table($table)->orderByDesc('id')->pluck('id') as $id) {
            DB::table($table)->where('id', $id)->update(['price' => DB::raw('price')]);
        }
    }

    private function runSeeders(array $seeders): void
    {
        foreach ($seeders as $seeder) {
            Artisan::call('db:seed', ['--class' => "Database\\Seeders\\{$seeder}", '--force' => true]);
        }
    }

    public function testTheHistoryDoesNotDependOnThePhysicalOrderOfThePlates()
    {
        $seeded = $this->history();
        $this->emptyDatabase();

        $this->runSeeders(self::BEFORE_ORDERS);
        $this->scramblePhysicalOrder('plates');
        $this->runSeeders(['OrdersTableSeeder', 'OrderHistorySeeder']);

        $again = $this->history();
        $this->assertGreaterThan(50, count($again), 'the test must compare a real history');
        foreach ($again as $key => $order) {
            $this->assertSame($seeded[$key] ?? null, $order, "order {$key}");
        }
    }
}
