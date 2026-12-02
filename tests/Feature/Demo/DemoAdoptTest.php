<?php

namespace Tests\Feature\Demo;

use App\Demo\DemoGuard;
use App\Demo\DemoRows;
use App\Demo\DemoState;
use App\Order;
use App\Restaurant;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Demo\Concerns\DemoSnapshots;
use Tests\TestCase;

// foodsy:demo:adopt (§9.15): an existing seeded database gets exactly the demo keys of an install,
// rows written by people stay unmarked, nothing else changes
class DemoAdoptTest extends TestCase
{
    use DemoSnapshots, RefreshDatabase;

    private const OPTIONS = ['--as-of' => '2026-11-23', '--profile' => 'test'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['demo_data.refresh' => true, 'demo_data.instance' => false]);
    }

    /** a database seeded before demo_key existed, plus what people did with it afterwards */
    private function legacyDatabase(): array
    {
        $seeded = $this->snapshot();
        foreach (DemoRows::TABLES as $table) {
            DB::table($table)->update(['demo_key' => null]);
        }

        $visitor = User::create(['name' => 'Vera', 'last_name' => 'Visitor', 'email' => 'vera@example.org', 'password' => 'secret-123']);
        $restaurant = Restaurant::where('name', 'the garage')->firstOrFail();
        $plate = $restaurant->plates()->firstOrFail();
        $mine = DB::table('plates')->insertGetId([
            'restaurant_id' => $restaurant->id, 'name' => 'Visitor special', 'slug' => 'visitor-special-x', 'ingredients' => 'house sauce', 'description' => 'Added by a visitor', 'img' => null, 'price' => 9.5,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // a real order paid with the fake gateway before the install day, and one after it
        $real = [];
        foreach (['2026-11-20 12:00:00', '2026-11-30 19:00:00'] as $at) {
            $real[] = DB::table('orders')->insertGetId([
                'restaurant_id' => $restaurant->id, 'price' => 12, 'status' => Order::PAID, 'payment_driver' => 'fake',
                'transaction_id' => 'fake_abcd1234', 'customer_name' => 'Vera', 'customer_lastName' => 'Visitor',
                'customer_email' => 'vera@example.org', 'customer_phone' => '0441234567', 'customer_address' => 'Bahnhofstrasse 1',
                'created_at' => $at, 'updated_at' => $at,
            ]);
        }
        // the demo customer ordered for real after the install day
        $mario = User::where('email', config('demo.accounts.customer.email'))->firstOrFail();
        $real[] = DB::table('orders')->insertGetId([
            'restaurant_id' => $restaurant->id, 'user_id' => $mario->id, 'price' => 20, 'status' => Order::FAILED, 'payment_driver' => 'fake',
            'customer_name' => 'Mario', 'customer_lastName' => 'Rossi', 'customer_email' => $mario->email,
            'customer_phone' => '0441234567', 'customer_address' => 'Langstrasse 1', 'created_at' => '2026-11-28 12:00:00', 'updated_at' => '2026-11-28 12:00:00',
        ]);
        DB::table('order_plate')->insert(['order_id' => $real[0], 'plate_id' => $plate->id, 'quantity' => 1, 'unit_price' => 12, 'options_key' => '']);

        return [$seeded, ['user' => $visitor->id, 'plate' => $mine, 'orders' => $real]];
    }

    public function testAdoptedDatabaseHasTheKeysOfAnInstall()
    {
        [$seeded, $people] = $this->legacyDatabase();

        $this->artisan('foodsy:demo:adopt', self::OPTIONS)->expectsOutputToContain('Database adopted')->assertSuccessful();

        $now = $this->snapshot();
        foreach (DemoRows::TABLES as $table) {
            $this->assertSame($seeded[$table]['keys'], $now[$table]['keys'], "$table keys");
            $this->assertSame($seeded[$table]['marked'], $now[$table]['marked'], "$table marked");
        }
        // what people wrote stays unmarked
        $this->assertNull(DB::table('users')->where('id', $people['user'])->value('demo_key'));
        $this->assertNull(DB::table('plates')->where('id', $people['plate'])->value('demo_key'));
        $this->assertSame(0, DB::table('orders')->whereIn('id', $people['orders'])->whereNotNull('demo_key')->count());

        $install = DemoState::install();
        $this->assertSame([DemoGuard::INSTALLED, 'adopt', '2024-01-01', '2026-11-23'], [$install['status'], $install['mode'], $install['epoch'], $install['as_of']]);
        $this->assertSame(DemoGuard::INSTALLED, DemoGuard::state());
    }

    public function testDryRunWritesNothing()
    {
        [$seeded] = $this->legacyDatabase();

        $this->artisan('foodsy:demo:adopt', self::OPTIONS + ['--dry-run' => true])
            ->expectsOutputToContain("{$seeded['orders']['marked']} orders")->assertSuccessful();

        $this->assertSame(0, DB::table('orders')->whereNotNull('demo_key')->count());
        $this->assertNull(DemoState::install());
    }

    public function testRefusals()
    {
        $this->legacyDatabase();

        // the day is required, production never, an installed demo is not adopted twice
        $this->artisan('foodsy:demo:adopt', ['--profile' => 'test'])->assertFailed();
        $this->app['env'] = 'production';
        config(['demo_data.instance' => true]);
        $this->artisan('foodsy:demo:adopt', self::OPTIONS)->assertFailed();
        $this->app['env'] = 'testing';
        $this->assertSame(0, DB::table('users')->whereNotNull('demo_key')->count());

        $this->artisan('foodsy:demo:adopt', self::OPTIONS)->assertSuccessful();
        $this->artisan('foodsy:demo:adopt', self::OPTIONS)->expectsOutputToContain('already installed')->assertFailed();
    }
}
