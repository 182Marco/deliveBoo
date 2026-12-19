<?php

namespace Tests\Feature\Demo;

use App\Demo\Continuation;
use App\Demo\DemoGuard;
use App\Demo\DemoState;
use App\Order;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// foodsy:demo:reshape: an installed demo is brought to the current shape (restaurants outside the plan go, the rest is written again)
class DemoReshapeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['demo_data.refresh' => true, 'demo_data.instance' => false]);
        DemoState::put('install', ['status' => DemoGuard::INSTALLED, 'mode' => 'install', 'profile' => 'test', 'epoch' => '2024-01-01', 'as_of' => '2026-11-23']);
        DemoState::put(Continuation::HORIZON, '2026-12-01');
        $this->travelTo(Carbon::parse('2026-12-05 19:40:00', 'UTC'));
    }

    /** a restaurant of the group outside the plan, with a dish and an order */
    private function extra(): int
    {
        $owner = User::where('email', config('demo.accounts.restaurateur.email'))->firstOrFail();
        $row = (array) DB::table('restaurants')->where('user_id', $owner->id)->orderBy('id')->first();
        unset($row['id']);
        $id = DB::table('restaurants')->insertGetId(['name' => 'Extra Place', 'slug' => 'extra-place', 'demo_key' => 'rest:extra'] + $row);
        $dish = (array) DB::table('plates')->whereNotNull('demo_key')->orderBy('id')->first();
        unset($dish['id']);
        $plate = DB::table('plates')->insertGetId(['restaurant_id' => $id, 'name' => 'Extra dish', 'slug' => 'extra-dish', 'price' => 9, 'demo_key' => 'plate:extra'] + $dish);
        $order = DB::table('orders')->insertGetId([
            'restaurant_id' => $id, 'customer_name' => 'A', 'customer_lastName' => 'B', 'customer_email' => 'x@example.com', 'customer_phone' => '1', 'customer_address' => 'x',
            'price' => 9, 'status' => Order::PAID, 'demo_key' => 'ord:extra', 'created_at' => '2026-10-01 12:00:00', 'updated_at' => '2026-10-01 12:00:00',
        ]);
        DB::table('order_plate')->insert(['order_id' => $order, 'plate_id' => $plate, 'quantity' => 1, 'unit_price' => 9, 'options_key' => '']);

        return $id;
    }

    public function testADryRunReportsAndWritesNothing()
    {
        $id = $this->extra();
        $before = DB::table('orders')->count();

        $this->artisan('foodsy:demo:reshape')->expectsOutputToContain('Extra Place')->expectsOutputToContain('Dry run')->assertSuccessful();

        $this->assertSame($before, DB::table('orders')->count());
        $this->assertTrue(DB::table('restaurants')->where('id', $id)->exists());
    }

    public function testApplyRemovesWhatIsOutsideThePlanAndWritesTheHistoryAgain()
    {
        $id = $this->extra();
        $person = DB::table('orders')->insertGetId([
            'restaurant_id' => DB::table('restaurants')->where('slug', 'the-garage')->value('id'), 'customer_name' => 'P', 'customer_lastName' => 'Q', 'customer_email' => 'p@example.com',
            'customer_phone' => '1', 'customer_address' => 'x', 'price' => 5, 'status' => Order::PAID, 'created_at' => '2026-10-02 12:00:00', 'updated_at' => '2026-10-02 12:00:00',
        ]);
        $hub = DB::table('orders')->where('transaction_id', 'like', 'hub-%')->count();
        $this->assertGreaterThan(0, $hub);

        $this->artisan('foodsy:demo:reshape', ['--apply' => true])->expectsOutputToContain('Demo reshaped')->assertSuccessful();

        $this->assertFalse(DB::table('restaurants')->where('id', $id)->exists());
        $this->assertSame(0, DB::table('orders')->where('demo_key', 'ord:extra')->count());
        $this->assertGreaterThan(0, DB::table('orders')->where('transaction_id', 'like', 'hub-%')->count(), 'the history of the group is written again');
        $this->assertTrue(DB::table('orders')->where('id', $person)->exists(), "a person's order stays");
        $this->assertSame('2026-11-23', DemoState::get(Continuation::HORIZON), 'the next refresh writes the days after the install again');
        $mario = User::where('email', config('demo.accounts.customer.email'))->firstOrFail();
        $this->assertTrue($mario->orders()->exists());
    }

    public function testItRefusesADatabaseThatIsNotAnInstalledDemo()
    {
        DB::table('demo_state')->delete();
        $this->artisan('foodsy:demo:reshape', ['--apply' => true])->assertFailed();
    }
}
