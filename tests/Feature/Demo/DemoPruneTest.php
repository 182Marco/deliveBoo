<?php

namespace Tests\Feature\Demo;

use App\Demo\DemoGuard;
use App\Demo\DemoState;
use App\Demo\MonthlyStats;
use App\Demo\RunLog;
use App\Order;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// The pruning beyond the retention window (§9.12, step 7): only demo rows of frozen and verified months, in an order
// that never breaks a foreign key; people's rows and the 2021 history stay; a failed verification stops everything
// after the failing month; a run cut by the time limit is finished by the next one; --dry-run writes nothing.
// On 2029-10-15 the window starts on 2026-10-01: every month of the test profile before it leaves.
class DemoPruneTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['demo_data.refresh' => true]);
        DemoState::put('install', ['status' => DemoGuard::INSTALLED, 'mode' => 'install', 'profile' => 'test', 'epoch' => '2024-01-01', 'as_of' => '2026-11-23']);
        $this->travelTo(Carbon::parse('2029-10-15 10:00:00', 'UTC'));
    }

    private function prunable(string $before = '2026-10-01')
    {
        return DB::table('orders')->whereNotNull('demo_key')->where('demo_key', 'not like', 'legacy:%')->where('created_at', '<', $before);
    }

    public function testOnlyDemoRowsOfFrozenMonthsGoAndNoForeignKeyBreaks()
    {
        $owner = User::where('email', config('demo.accounts.restaurateur.email'))->firstOrFail();
        $restaurant = $owner->restaurants()->orderBy('id')->value('id');
        // a person's order in an old month, and a person's review on an old demo order
        $personal = DB::table('orders')->insertGetId([
            'restaurant_id' => $restaurant, 'price' => 21.5, 'status' => Order::PAID, 'fulfillment_status' => Order::DELIVERED,
            'payment_driver' => 'fake', 'transaction_id' => 'fake_person', 'customer_name' => 'Pia', 'customer_lastName' => 'Person',
            'customer_email' => 'pia@example.org', 'customer_phone' => '044', 'customer_address' => 'Seefeldstrasse 2',
            'created_at' => '2026-09-10 12:00:00', 'updated_at' => '2026-09-10 12:00:00',
        ]);
        $demoOrder = $this->prunable()->whereNotExists(fn ($q) => $q->from('reviews')->whereColumn('reviews.order_id', 'orders.id'))
            ->where('status', Order::PAID)->orderBy('id')->firstOrFail();
        $review = DB::table('reviews')->insertGetId(['restaurant_id' => $demoOrder->restaurant_id, 'order_id' => $demoOrder->id, 'rating' => 4,
            'comment' => 'Still warm.', 'is_current' => true, 'created_at' => '2026-09-11 09:00:00', 'updated_at' => '2026-09-11 09:00:00']);
        $prunableIds = $this->prunable()->pluck('id');
        $demoReviews = DB::table('reviews')->whereNotNull('demo_key')->whereIn('order_id', $prunableIds)->pluck('id');
        $legacy = DB::table('orders')->where('demo_key', 'like', 'legacy:%')->count();
        $gross = DB::table('orders')->where('restaurant_id', $restaurant)->where('status', Order::PAID)
            ->where(fn ($q) => $q->whereNull('fulfillment_status')->orWhere('fulfillment_status', '<>', Order::CANCELLED))
            ->where('created_at', '>=', '2026-09-01')->where('created_at', '<', '2026-10-01')->count();
        $kept = DB::table('orders')->where('created_at', '>=', '2026-10-01')->count();
        $this->assertGreaterThan(20, $prunableIds->count());
        $this->assertNotEmpty($demoReviews);
        // a demo campaign used by the old demo order: the redemption goes before the order, the campaign stays
        $campaign = DB::table('promotions')->insertGetId(['restaurant_id' => $demoOrder->restaurant_id, 'name' => 'Campaign', 'kind' => 'percent',
            'scope' => 'items', 'value' => 10, 'status' => 'active', 'demo_key' => 'campaign:prune', 'created_at' => '2026-09-01 00:00:00', 'updated_at' => '2026-09-01 00:00:00']);
        DB::table('promotion_redemptions')->insert(['promotion_id' => $campaign, 'order_id' => $demoOrder->id, 'restaurant_id' => $demoOrder->restaurant_id,
            'discount' => 2, 'eligible_subtotal' => 20, 'served_at' => '2026-09-10 12:00:00', 'status' => 'paid', 'demo_key' => 'redemption:prune',
            'created_at' => '2026-09-10 12:00:00', 'updated_at' => '2026-09-10 12:00:00']);

        Artisan::call('foodsy:demo:maintain');

        $this->assertDatabaseMissing('promotion_redemptions', ['demo_key' => 'redemption:prune']);
        $this->assertDatabaseHas('promotions', ['id' => $campaign]);

        $this->assertSame(0, $this->prunable()->count());
        $this->assertSame(0, DB::table('reviews')->whereIn('id', $demoReviews)->count(), 'demo reviews of pruned orders');
        $this->assertSame(0, DB::table('order_plate')->whereIn('order_id', $prunableIds)->count(), 'lines of pruned orders');
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
        $this->assertSame($legacy, DB::table('orders')->where('demo_key', 'like', 'legacy:%')->count(), '2021 history');
        $this->assertSame($kept, DB::table('orders')->where('created_at', '>=', '2026-10-01')->count(), 'months inside the window');
        $this->assertTrue(DB::table('orders')->where('id', $personal)->exists(), "a person's order");
        $this->assertNull(DB::table('reviews')->where('id', $review)->value('order_id'), "a person's review stays, without its order");
        $this->assertSame('Still warm.', DB::table('reviews')->where('id', $review)->value('comment'));
        $this->assertSame(0, DB::table('stats_monthly')->where('status', MonthlyStats::FROZEN)->whereNull('pruned_at')->count());
        // the month was frozen with every order of it, the person's one included
        $this->assertSame($gross, (int) DB::table('stats_monthly')->where('scope_key', "r:{$restaurant}")->where('month', '2026-09')->value('gross_orders'));
        $run = RunLog::last('maintain');
        $this->assertSame($prunableIds->count(), $run['counts']['pruned_orders']);
        $this->assertSame($demoReviews->count(), $run['counts']['pruned_reviews']);
    }

    public function testADryRunWritesNothing()
    {
        $orders = DB::table('orders')->count();

        // the invariants fail years after the last refresh: the report is still complete
        $this->artisan('foodsy:demo:maintain', ['--dry-run' => true])->expectsOutputToContain('freeze      ')->expectsOutputToContain('pruning     ');

        $this->assertSame($orders, DB::table('orders')->count());
        $this->assertSame(0, DB::table('stats_monthly')->count());
        $this->assertNull(RunLog::last('maintain'));
        $this->assertNull(DemoState::get('size_history'));
    }

    public function testAMonthThatStillDiffersAfterARewriteStopsFreezingAndPruning()
    {
        // something keeps changing the stored row of June 2026: the verification can never agree
        DB::unprepared("CREATE TRIGGER stats_tamper AFTER UPDATE ON stats_monthly WHEN NEW.month = '2026-06' AND NEW.scope_key = 'all'
            BEGIN UPDATE stats_monthly SET gross_orders = gross_orders + 1 WHERE id = NEW.id; END");
        DB::unprepared("CREATE TRIGGER stats_tamper_insert AFTER INSERT ON stats_monthly WHEN NEW.month = '2026-06' AND NEW.scope_key = 'all'
            BEGIN UPDATE stats_monthly SET gross_orders = gross_orders + 1 WHERE id = NEW.id; END");
        $after = $this->prunable()->where('created_at', '>=', '2026-06-01')->count();
        $this->assertGreaterThan(0, $after);

        $this->artisan('foodsy:demo:maintain')->assertFailed();

        $this->assertSame('2026-05', DB::table('stats_monthly')->where('status', MonthlyStats::FROZEN)->max('month'), 'frozen only before the failing month');
        $this->assertSame(0, $this->prunable('2026-06-01')->count(), 'the months before it are pruned');
        $this->assertSame($after, $this->prunable()->where('created_at', '>=', '2026-06-01')->count(), 'nothing from the failing month on');
        $this->assertFalse(RunLog::last('maintain')['ok']);
        $this->assertStringContainsString('2026-06', RunLog::last('maintain')['error']);
    }

    public function testARunCutByTheTimeLimitIsFinishedByTheNextOne()
    {
        $count = $this->prunable()->count();
        config(['demo_data.max_run_seconds' => 0]);

        $this->artisan('foodsy:demo:maintain')->expectsOutputToContain('continues next run');

        $this->assertSame($count, $this->prunable()->count());
        $this->assertSame('2026-09', DB::table('stats_monthly')->where('status', MonthlyStats::FROZEN)->max('month'));

        config(['demo_data.max_run_seconds' => 900]);
        Artisan::call('foodsy:demo:maintain');

        $this->assertSame(0, $this->prunable()->count());
        $this->assertSame(0, DB::table('stats_monthly')->where('status', MonthlyStats::FROZEN)->whereNull('pruned_at')->count());
    }
}
