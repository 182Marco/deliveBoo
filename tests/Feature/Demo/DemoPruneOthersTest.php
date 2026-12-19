<?php

namespace Tests\Feature\Demo;

use App\Demo\DemoGuard;
use App\Demo\DemoState;
use App\Demo\Pruning;
use App\Order;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The orders of the restaurants that are not the demo owner's only live a few days: the cron slides the window, the rest stays. */
class DemoPruneOthersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['demo_data.refresh' => true, 'demo_data.others_keep_days' => 100]);
        DemoState::put('install', ['status' => DemoGuard::INSTALLED, 'mode' => 'install', 'profile' => 'test', 'epoch' => '2024-01-01', 'as_of' => '2026-11-23']);
        $this->travelTo(Carbon::parse('2027-03-01 10:00:00', 'UTC'));
    }

    private function order(int $restaurant, ?string $key, string $at, ?int $user = null): int
    {
        return DB::table('orders')->insertGetId([
            'restaurant_id' => $restaurant, 'customer_name' => 'A', 'customer_lastName' => 'B', 'customer_email' => 'x@example.com', 'customer_phone' => '1',
            'customer_address' => 'x', 'price' => 10, 'status' => Order::PAID, 'demo_key' => $key, 'user_id' => $user, 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    public function testOnlyOldOrdersOfTheOtherRestaurantsAreRemoved()
    {
        $owner = User::where('email', config('demo.accounts.restaurateur.email'))->firstOrFail();
        $mario = User::where('email', config('demo.accounts.customer.email'))->firstOrFail();
        $mine = (int) DB::table('restaurants')->where('user_id', $owner->id)->orderBy('id')->value('id');
        $other = (int) DB::table('restaurants')->where('user_id', '!=', $owner->id)->orderBy('id')->value('id');

        $old = $this->order($other, 'ord:t:old', '2026-10-01 12:00:00');
        $recent = $this->order($other, 'ord:t:recent', '2027-02-20 12:00:00');
        $marios = $this->order($other, 'ord:t:mario', '2026-10-01 12:00:00', $mario->id);
        $romitis = $this->order($mine, 'ord:t:romiti', '2026-10-01 12:00:00');
        $legacy = $this->order($other, 'legacy:t:1', '2026-10-01 12:00:00');
        $person = $this->order($other, null, '2026-10-01 12:00:00');
        DB::table('order_plate')->insert(['order_id' => $old, 'plate_id' => DB::table('plates')->where('restaurant_id', $other)->value('id'), 'quantity' => 1, 'unit_price' => 5, 'options_key' => '']);

        $dry = Pruning::others(null, true);
        $this->assertGreaterThanOrEqual(1, $dry['orders']);
        $this->assertTrue(DB::table('orders')->where('id', $old)->exists(), 'a dry run writes nothing');

        Pruning::others();

        $this->assertFalse(DB::table('orders')->where('id', $old)->exists());
        $this->assertSame(0, DB::table('order_plate')->where('order_id', $old)->count());
        foreach ([$recent, $marios, $romitis, $legacy, $person] as $id) {
            $this->assertTrue(DB::table('orders')->where('id', $id)->exists(), "order {$id} stays");
        }
        $this->assertSame(0, DB::table('orders')->whereNotNull('demo_key')->where('demo_key', 'not like', 'legacy:%')->whereIn('restaurant_id', DB::table('restaurants')->where('user_id', '!=', $owner->id)->select('id'))
            ->where('created_at', '<', '2026-11-01')->whereNull('user_id')->count());
    }
}
