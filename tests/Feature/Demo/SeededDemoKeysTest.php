<?php

namespace Tests\Feature\Demo;

use App\Demo\DemoKeys;
use App\Demo\DemoRows;
use Database\Seeders\CustomerProfilesSeeder;
use Database\Seeders\DemoOwnerHistorySeeder;
use Database\Seeders\OrderHistorySeeder;
use Database\Seeders\Support\SeedTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// Step 3 of the demo-data plan: every row written by the seeders carries its demo_key, and the
// seeded dates depend only on the install day (SEED_AS_OF in phpunit.xml)
class SeededDemoKeysTest extends TestCase
{
    use RefreshDatabase;

    public function testEverySeededRowIsMarked()
    {
        foreach (DemoRows::TABLES as $table) {
            $this->assertGreaterThan(0, DB::table($table)->count(), $table);
            $this->assertSame(0, DB::table($table)->whereNull('demo_key')->count(), "$table rows without demo_key");
        }
    }

    public function testKeysFollowTheNaturalKeys()
    {
        $user = DB::table('users')->where('email', config('demo.accounts.customer.email'))->first();
        $this->assertSame(DemoKeys::user($user->email), $user->demo_key);

        $plate = DB::table('plates')->first();
        $this->assertSame(DemoKeys::plate($plate->slug), $plate->demo_key);

        $restaurant = DB::table('restaurants')->where('name', 'the garage')->first();
        $this->assertSame(DemoKeys::restaurant($restaurant->slug), $restaurant->demo_key);

        // the original 2021 orders are legacy, generated orders are not
        $this->assertGreaterThan(0, DB::table('orders')->where('created_at', '<', '2022-01-01')->count());
        $this->assertSame(0, DB::table('orders')->where('created_at', '<', '2022-01-01')->where('demo_key', 'not like', DemoRows::LEGACY_PREFIX.'%')->count());
        $this->assertSame(0, DB::table('orders')->where('created_at', '>=', '2022-01-01')->where('demo_key', 'like', DemoRows::LEGACY_PREFIX.'%')->count());

        // a review's key is derived from its order's key
        $review = DB::table('reviews')->join('orders', 'orders.id', '=', 'reviews.order_id')
            ->first(['reviews.demo_key as review', 'orders.demo_key as order']);
        $this->assertSame(DemoKeys::review($review->order), $review->review);
    }

    public function testSeededHistoryEndsOnTheInstallDay()
    {
        $this->assertSame('2026-11-23', SeedTime::asOf());
        $this->assertSame('2025-01-01', OrderHistorySeeder::from());
        $this->assertSame('2026-11-21', OrderHistorySeeder::to());
        $this->assertSame('2026-09-01', DemoOwnerHistorySeeder::from(['months' => 3]));
        $this->assertSame('2024-01-01', DemoOwnerHistorySeeder::from(['months' => 35]));

        $this->assertSame(0, DB::table('orders')->where('created_at', '>', '2026-11-23 23:59:59')->count());
        $this->assertSame(0, DB::table('reviews')->where('created_at', '>', '2026-11-23 23:59:59')->count());
    }

    public function testMarioHolidaysFollowTheYearlyRule()
    {
        $onHoliday = fn (string $day) => (new \ReflectionMethod(CustomerProfilesSeeder::class, 'onHoliday'))
            ->invoke(null, \Illuminate\Support\Carbon::parse($day));

        // the dates of the previous fixed list, and the same rule in later years
        foreach (['2025-07-28', '2025-08-10', '2026-08-03', '2026-08-16', '2027-08-02', '2027-08-15'] as $day) {
            $this->assertTrue($onHoliday($day), $day);
        }
        foreach (['2025-07-27', '2025-08-11', '2026-08-02', '2026-08-17', '2027-08-01', '2027-08-16'] as $day) {
            $this->assertFalse($onHoliday($day), $day);
        }
    }

    public function testKeyHelpers()
    {
        $this->assertSame('rev:abc', DemoKeys::review('ord:abc'));
        $this->assertSame('legacy:rev:abc', DemoKeys::review('legacy:abc'));
        $this->assertSame(['ord:'.substr(sha1('A|x@y.ch|2026-01-01 12:00:00'), 0, 40), 'ord:'.substr(sha1('A|x@y.ch|2026-01-01 12:00:00'), 0, 40).'#2'],
            DemoKeys::orders([['A', 'X@y.ch', '2026-01-01 12:00:00'], ['A', 'x@y.ch', '2026-01-01 12:00:00']]));
        $long = str_repeat('a', 80).'@example.com';
        $this->assertSame('seed:user:'.sha1($long), DemoKeys::user($long));
        $this->assertLessThanOrEqual(DemoKeys::LENGTH, strlen(DemoKeys::user($long)));
    }
}
