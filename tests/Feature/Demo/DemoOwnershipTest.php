<?php

namespace Tests\Feature\Demo;

use App\Demo\DemoGuard;
use App\Demo\DemoState;
use App\Order;
use App\Review;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// Ownership of the data (§9.3): what people do in the demo stays exactly as they left it after the
// automatic refresh and upkeep, even years later: refresh (step 6) and the pruning beyond 36 months (step 7);
// the visitor cleanup adds its own cases in step 8.
class DemoOwnershipTest extends TestCase
{
    use RefreshDatabase;

    public function testUsageDataSurvivesYearsOfRefreshAndUpkeep()
    {
        config(['demo_data.refresh' => true]);
        DemoState::put('install', ['status' => DemoGuard::INSTALLED, 'mode' => 'install', 'profile' => 'test', 'epoch' => '2024-01-01', 'as_of' => '2026-11-23']);
        $this->travelTo(Carbon::parse('2026-11-26 18:00:00', 'UTC'));

        $owner = User::where('email', config('demo.accounts.restaurateur.email'))->firstOrFail();
        $mario = User::where('email', config('demo.accounts.customer.email'))->firstOrFail();
        $restaurant = $owner->restaurants()->whereNotNull('demo_key')->orderBy('name')->firstOrFail();
        $plate = $restaurant->plates()->whereNotNull('demo_key')->orderBy('name')->firstOrFail();

        // a visitor's account, and real orders: an old one, a recent one still on its way, one by Mario
        $visitor = User::create(['name' => 'Vera', 'last_name' => 'Visitor', 'email' => 'vera@example.org', 'password' => 'secret-123']);
        $order = fn (array $extra) => DB::table('orders')->insertGetId($extra + [
            'restaurant_id' => $restaurant->id, 'price' => 12, 'status' => Order::PAID, 'payment_driver' => 'fake',
            'transaction_id' => 'fake_'.uniqid(), 'customer_name' => 'Vera', 'customer_lastName' => 'Visitor',
            'customer_email' => 'vera@example.org', 'customer_phone' => '044', 'customer_address' => 'Bahnhofstrasse 1',
        ]);
        $old = $order(['fulfillment_status' => Order::DELIVERED, 'created_at' => '2025-03-01 12:00:00', 'updated_at' => '2025-03-01 12:00:00']);
        $recent = $order(['fulfillment_status' => Order::PREPARING, 'created_at' => '2026-11-26 17:50:00', 'updated_at' => '2026-11-26 17:50:00']);
        $byMario = $order(['user_id' => $mario->id, 'customer_email' => $mario->email, 'fulfillment_status' => Order::DELIVERED,
            'delivered_at' => '2026-11-25 19:40:00', 'created_at' => '2026-11-25 19:00:00', 'updated_at' => '2026-11-25 19:40:00']);

        // Mario reviews his real order; Federico answers a demo review and changes a price
        $review = DB::table('reviews')->insertGetId(['restaurant_id' => $restaurant->id, 'user_id' => $mario->id, 'order_id' => $byMario,
            'rating' => 2, 'comment' => 'Cold fries.', 'is_current' => true, 'created_at' => '2026-11-26 09:00:00', 'updated_at' => '2026-11-26 09:00:00']);
        $demoReview = DB::table('reviews')->where('restaurant_id', $restaurant->id)->whereNotNull('demo_key')->whereNull('reply')->orderBy('id')->firstOrFail();
        DB::table('reviews')->where('id', $demoReview->id)->update(['reply' => 'Thank you, see you soon!', 'replied_at' => '2026-11-26 10:00:00', 'updated_at' => '2026-11-26 10:00:00']);
        DB::table('plates')->where('id', $plate->id)->update(['price' => 99.5]);
        DB::table('saved_restaurants')->insert(['user_id' => $visitor->id, 'restaurant_id' => $restaurant->id, 'created_at' => now(), 'updated_at' => now()]);

        $snapshot = fn () => [
            'orders' => DB::table('orders')->whereIn('id', [$old, $recent, $byMario])->orderBy('id')->get()->map(fn ($o) => (array) $o)->all(),
            // is_current is derived by RestaurantRating (only the latest review of a customer counts): a later
            // review of the same customer moves it, as it would in real use; everything written by people stays
            'reviews' => DB::table('reviews')->whereIn('id', [$review, $demoReview->id])->orderBy('id')->get()
                ->map(fn ($r) => array_diff_key((array) $r, ['is_current' => true]))->all(),
            'visitor' => (array) DB::table('users')->where('id', $visitor->id)->first(),
            'mario' => (array) DB::table('users')->where('id', $mario->id)->first(),
            'price' => DB::table('plates')->where('id', $plate->id)->value('price'),
            'saved' => DB::table('saved_restaurants')->where('user_id', $visitor->id)->count(),
        ];
        $before = $snapshot();

        // one refresh and one upkeep every month for two years
        for ($month = 1; $month <= 24; $month++) {
            $this->travelTo(Carbon::parse('2026-11-26 18:00:00', 'UTC')->addMonthsNoOverflow($month));
            Artisan::call('foodsy:demo:refresh', ['--max-days' => 40]);
            Artisan::call('foodsy:demo:maintain');
        }

        $this->assertEquals($before, $snapshot());
        // the upkeep pruned the demo detail beyond 36 months (from 2025-11 on 2028-11-26), never the rows above
        $this->assertSame('2025-10', DB::table('stats_monthly')->where('status', 'frozen')->max('month'));
        $this->assertSame(0, DB::table('orders')->whereNotNull('demo_key')->where('demo_key', 'not like', 'legacy:%')
            ->where('created_at', '<', '2025-11-01')->count());
        $this->assertGreaterThan(0, DB::table('orders')->where('demo_key', 'like', 'legacy:%')->count());
        $this->assertGreaterThan(0, DB::table('orders')->where('demo_key', 'like', 'live:%')->where('created_at', '>=', '2028-10-01')->count(), 'the demo kept going');
        $this->assertSame(0, DB::table('order_plate')->join('orders', 'orders.id', '=', 'order_plate.order_id')
            ->where('orders.demo_key', 'like', 'live:%')->where('order_plate.plate_id', $plate->id)->where('order_plate.options_key', '')
            ->where('order_plate.unit_price', '<>', 99.5)
            ->where('orders.created_at', '>', '2026-11-27')->count(), 'new orders pay the price the restaurateur set (extras on top for customised lines)');
    }
}
