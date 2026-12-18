<?php

namespace Tests\Feature\Demo;

use App\Demo\Continuation;
use App\Demo\DemoGuard;
use App\Demo\DemoState;
use App\Order;
use App\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// App\Demo\Continuation (§9.5, level L2 of §11.2): the live days are the same whether they are written in
// one run, day by day, hour by hour or after skipped runs; nothing is written twice or in the future
class DemoContinuationTest extends TestCase
{
    use RefreshDatabase;

    // the suite's database is seeded as of 2026-11-23 (phpunit.xml), test profile
    private const AS_OF = '2026-11-23';
    private const END = '2026-12-05 19:40:00';

    protected function setUp(): void
    {
        parent::setUp();
        DemoState::put('install', ['status' => DemoGuard::INSTALLED, 'mode' => 'install', 'profile' => 'test', 'epoch' => '2024-01-01', 'as_of' => self::AS_OF]);
    }

    private function runAt(string $utc, ?int $maxDays = null): array
    {
        CarbonImmutable::setTestNow($utc);
        try {
            return Continuation::forInstalled()->run(CarbonImmutable::parse($utc, 'UTC'), $maxDays);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    /** everything the generator wrote, with the columns that move over time */
    private function fingerprint(): array
    {
        // the customer by email, not by id: the ids of a sequence (PostgreSQL) do not go back with a rollback
        $orders = DB::table('orders')->leftJoin('users', 'users.id', '=', 'orders.user_id')->where('orders.demo_key', 'like', 'live:%')->orderBy('orders.demo_key')
            ->get(['orders.demo_key', 'orders.restaurant_id', 'users.email as user_email', 'orders.price', 'orders.status', 'orders.fulfillment_status', 'orders.delivered_at', 'orders.customer_email', 'orders.created_at', 'orders.updated_at'])
            ->map(fn ($o) => (array) $o)->all();
        $lines = DB::table('order_plate')->join('orders', 'orders.id', '=', 'order_plate.order_id')->where('orders.demo_key', 'like', 'live:%')
            ->orderBy('orders.demo_key')->orderBy('order_plate.plate_id')->orderBy('order_plate.options_key')
            ->get(['orders.demo_key', 'plate_id', 'quantity', 'unit_price', 'options_key'])->map(fn ($l) => (array) $l)->all();
        $reviews = DB::table('reviews')->join('orders', 'orders.id', '=', 'reviews.order_id')->where('orders.demo_key', 'like', 'live:%')
            ->orderBy('reviews.demo_key')->get(['reviews.demo_key', 'rating', 'comment', 'reply', 'replied_at', 'reviews.created_at', 'reviews.updated_at'])
            ->map(fn ($r) => (array) $r)->all();
        $users = DB::table('users')->where('created_at', '>', '2026-11-20')->whereNotNull('demo_key')->orderBy('email')
            ->get(['email', 'demo_key', 'created_at'])->map(fn ($u) => (array) $u)->all();
        $closed = DB::table('orders')->where('demo_key', 'not like', 'live:%')->whereNotNull('demo_key')
            ->whereIn('fulfillment_status', [Order::RECEIVED, Order::PREPARING, Order::OUT_FOR_DELIVERY])->count();
        $ratings = DB::table('restaurants')->orderBy('id')->get(['id', 'rating_avg', 'rating_count'])->map(fn ($r) => (array) $r)->all();

        return compact('orders', 'lines', 'reviews', 'users', 'closed', 'ratings');
    }

    /** the same history written in two different ways must give the same rows */
    private function assertSameHistory(callable $a, callable $b): array
    {
        DB::beginTransaction();
        $a();
        $first = $this->fingerprint();
        DB::rollBack();

        $this->assertSame(0, DB::table('orders')->where('demo_key', 'like', 'live:%')->count(), 'clean start');
        $b();
        $second = $this->fingerprint();

        foreach ($first as $part => $rows) {
            $this->assertEquals($rows, $second[$part], $part);
        }

        return $first;
    }

    public function testOneRunEqualsDailyAndHourlyRuns()
    {
        $history = $this->assertSameHistory(
            fn () => $this->runAt(self::END),
            function () {
                foreach (['2026-11-24 08:05:00', '2026-11-25 21:10:00', '2026-11-28 12:00:00'] as $at) {
                    $this->runAt($at);
                }
                // the last day hour by hour (the day is written in pieces), then the final moment
                for ($h = 0; $h <= 18; $h++) {
                    $this->runAt(sprintf('2026-12-05 %02d:17:00', $h));
                }
                $this->runAt(self::END);
            },
        );

        $this->assertNotEmpty($history['orders']);
        $this->assertNotEmpty($history['reviews']);
        $this->assertGreaterThan(0, count(array_filter($history['reviews'], fn ($r) => $r['reply'] !== null)), 'some replies');
        $this->assertSame(0, $history['closed'], 'orders of the install day are closed');
    }

    public function testSkippedRunsAndCatchUpInSlices()
    {
        $this->assertSameHistory(
            fn () => $this->runAt(self::END),
            function () {
                // a long pause, then a catch-up limited to 4 days per run
                $this->runAt('2026-11-24 23:30:00');
                do {
                    $counts = $this->runAt(self::END, maxDays: 4);
                } while ($counts['days'] === 4);
            },
        );
    }

    public function testNothingInTheFutureNothingTwice()
    {
        $first = $this->runAt(self::END);
        $before = $this->fingerprint();

        $again = $this->runAt(self::END);

        $this->assertSame(0, $again['orders'] + $again['reviews'] + $again['replies'] + $again['customers'] + $again['closed']);
        $this->assertEquals($before, $this->fingerprint());
        $this->assertGreaterThan(0, $first['orders']);
        $this->assertSame(0, DB::table('orders')->where('created_at', '>', self::END)->count());
        $this->assertSame(0, DB::table('reviews')->where('created_at', '>', self::END)->count());
        $this->assertSame(0, DB::table('reviews')->where('replied_at', '>', self::END)->count());
        $this->assertSame('2026-12-04', DemoState::get(Continuation::HORIZON), 'the current day stays open');
        // the newest orders are still on their way, the older ones are delivered
        $this->assertSame(0, DB::table('orders')->where('demo_key', 'like', 'live:%')->where('created_at', '<', '2026-12-05 17:00:00')
            ->whereIn('fulfillment_status', [Order::RECEIVED, Order::PREPARING, Order::OUT_FOR_DELIVERY])->count());
    }

    public function testEveryDemoRestaurantOfTheOwnerKeepsSellingAndMarioKeepsOrdering()
    {
        $this->runAt(self::END);

        $owner = User::where('email', config('demo.accounts.restaurateur.email'))->firstOrFail();
        $ids = DB::table('restaurants')->where('user_id', $owner->id)->whereNotNull('demo_key')->pluck('id');
        $selling = DB::table('orders')->whereIn('restaurant_id', $ids)->where('demo_key', 'like', 'live:%')->distinct()->count('restaurant_id');
        $this->assertSame($ids->count(), $selling, 'every restaurant of the demo owner has live orders');

        $mario = User::where('email', config('demo.accounts.customer.email'))->firstOrFail();
        $this->assertGreaterThan(0, DB::table('orders')->where('user_id', $mario->id)->where('demo_key', 'like', 'live:mario:%')->count());
    }

    public function testRowsWrittenByPeopleAreNeverUsedNorTouched()
    {
        $restaurant = DB::table('restaurants')->whereNotNull('demo_key')->orderBy('id')->first();
        $visitorPlate = DB::table('plates')->insertGetId([
            'restaurant_id' => $restaurant->id, 'name' => 'Visitor special', 'slug' => 'visitor-special-y', 'ingredients' => 'house sauce',
            'description' => 'Added by a visitor', 'price' => 99.9, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $real = DB::table('orders')->insertGetId([
            'restaurant_id' => $restaurant->id, 'price' => 12, 'status' => Order::PAID, 'payment_driver' => 'fake', 'transaction_id' => 'fake_x',
            'fulfillment_status' => Order::RECEIVED, 'customer_name' => 'Vera', 'customer_lastName' => 'Visitor', 'customer_email' => 'vera@example.org',
            'customer_phone' => '044', 'customer_address' => 'Bahnhofstrasse 1', 'created_at' => '2026-11-26 12:00:00', 'updated_at' => '2026-11-26 12:00:00',
        ]);

        $this->runAt(self::END);

        $this->assertSame(0, DB::table('order_plate')->where('plate_id', $visitorPlate)->count());
        $this->assertSame(Order::RECEIVED, DB::table('orders')->where('id', $real)->value('fulfillment_status'));
        $this->assertNull(DB::table('orders')->where('id', $real)->value('demo_key'));
    }
}
