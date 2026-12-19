<?php

namespace Tests\Feature\Demo;

use App\Demo\Campaigns;
use App\Demo\Invariants;
use App\Demo\Timeline;
use App\Order;
use App\Promotion;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// The demo campaigns (step 22, §9.6): a deterministic calendar, the real engine pricing the history, idempotent, reversible,
// continuing with the clock, and never touching what a person wrote.
class DemoCampaignsTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $now;

    private Timeline $timeline;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2026-11-24 10:00:00', 'UTC');
        $this->timeline = new Timeline('2024-01-01', '2026-11-23');
    }

    /** demo orders at 18:30 (Zurich) inside the first campaign (a happy hour) of the first showcase place, with a line each */
    private function happyHourOrders(int $n = 3): int
    {
        $owner = DB::table('users')->where('email', config('demo.accounts.restaurateur.email'))->value('id');
        $place = DB::table('restaurants')->where('user_id', $owner)->whereNotNull('demo_key')->orderBy('id')->first();
        $plate = DB::table('plates')->where('restaurant_id', $place->id)->first();
        for ($i = 0; $i < $n; $i++) {
            $at = $this->timeline->epoch->addDays(9 + $i)->setTime(17, 30)->toDateTimeString();
            $id = DB::table('orders')->insertGetId([
                'restaurant_id' => $place->id, 'customer_name' => 'A', 'customer_lastName' => 'B', 'customer_email' => "t{$i}@example.com",
                'customer_phone' => '1', 'customer_address' => 'x', 'price' => 40, 'status' => Order::PAID, 'demo_key' => "ord:test:{$i}",
                'created_at' => $at, 'updated_at' => $at,
            ]);
            DB::table('order_plate')->insert(['order_id' => $id, 'plate_id' => $plate->id, 'quantity' => 2, 'unit_price' => 20, 'options_key' => '']);
        }

        return $place->id;
    }

    private function totals(): array
    {
        return [
            (float) DB::table('orders')->sum('price'), DB::table('orders')->whereNotNull('subtotal')->count(),
            DB::table('promotions')->count(), DB::table('promotion_redemptions')->count(),
        ];
    }

    public function testTheCalendarIsDeterministicAndHasEveryState()
    {
        $slugs = ['a', 'b', 'c', 'd', 'e', 'f', 'g'];
        $one = Campaigns::calendar($slugs, $this->timeline->epoch, $this->now->addDays(14));

        $this->assertEquals($one, Campaigns::calendar($slugs, $this->timeline->epoch, $this->now->addDays(14)));
        $this->assertCount(6, array_unique(array_column($one, 'slug')), 'six places only');
        $live = array_filter($one, fn ($c) => $c['starts'] && $c['starts'] <= $this->now && $c['ends'] > $this->now);
        $this->assertNotEmpty($live, 'one is running');
        $this->assertNotEmpty(array_filter($one, fn ($c) => $c['paused']), 'one is paused');
        $this->assertNotEmpty(array_filter($one, fn ($c) => $c['ends'] && $c['ends'] <= $this->now), 'some ended');
        // a later calendar only adds campaigns: the earlier ones keep their dates
        $later = Campaigns::calendar($slugs, $this->timeline->epoch, $this->now->addDays(200));
        $this->assertEquals($one, array_values(array_filter($later, fn ($c) => in_array($c['key'], array_column($one, 'key'), true))));
    }

    public function testRunPricesTheHistoryOnceAndRollbackRestoresIt()
    {
        $this->happyHourOrders();
        $before = $this->totals();
        $listValue = (float) DB::table('orders')->sum('price');
        $mine = fn () => DB::table('orders')->where('demo_key', 'like', 'ord:test:%');
        $mineBefore = (float) $mine()->sum('price');

        $first = Campaigns::run($this->now, $this->timeline);
        $after = $this->totals();

        $this->assertGreaterThan(0, $first['campaigns']);
        $this->assertGreaterThan(0, $first['priced'], 'some orders fall inside a campaign and qualify');
        $this->assertLessThan($listValue, $after[0], 'the charged value went down by the offers');
        $this->assertSame($first['priced'], $after[3]);
        $this->assertEqualsWithDelta(8.0 * (clone $mine())->whereNotNull('subtotal')->count(), $mineBefore - (float) $mine()->sum('price'), 0.01, 'a 20% happy hour on 2 x €20');
        $this->assertSame(0, DB::table('promotion_redemptions')->whereNull('demo_key')->count());
        // every priced order: price = subtotal - discount
        $bad = DB::table('orders')->whereNotNull('subtotal')->whereRaw('ABS(subtotal - discount - price) > 0.005')->count();
        $this->assertSame(0, $bad);

        // a second run changes nothing
        $again = Campaigns::run($this->now, $this->timeline);
        $this->assertSame(0, $again['campaigns']);
        $this->assertSame(0, $again['priced']);
        $this->assertSame($after, $this->totals());

        $restored = Campaigns::rollback();
        $this->assertSame($first['priced'], $restored);
        $end = $this->totals();
        $this->assertEqualsWithDelta($before[0], $end[0], 0.01);
        $this->assertSame([$before[1], $before[2], $before[3]], [$end[1], $end[2], $end[3]]);
        $this->assertSame(0, DB::table('order_plate')->where('discount', '>', 0)->count());
    }

    public function testWhatAPersonWroteIsNeverTouched()
    {
        $place = DB::table('restaurants')->where('user_id', DB::table('users')->where('email', config('demo.accounts.restaurateur.email'))->value('id'))->orderBy('id')->value('id');
        $mine = new Promotion(['name' => 'Mine', 'kind' => Promotion::PERCENT, 'scope' => Promotion::SCOPE_ITEMS, 'value' => 50]);
        $mine->restaurant_id = $place;
        $mine->status = Promotion::ACTIVE;
        $mine->save();
        $person = Order::whereNull('demo_key')->first();
        $personPrice = $person?->price;

        Campaigns::run($this->now, $this->timeline);
        Campaigns::rollback();

        $this->assertNotNull(Promotion::find($mine->id), 'a promotion of a person survives the rollback');
        $this->assertSame(0, $mine->fresh()->redemptions_count);
        if ($person) {
            $this->assertEquals($personPrice, $person->fresh()->price);
        }
    }

    public function testTheInvariantAndTheArchive()
    {
        $this->happyHourOrders();
        $this->assertArrayNotHasKey('campaigns', Invariants::check($this->now));
        Campaigns::run($this->now, $this->timeline);

        $this->assertArrayHasKey('campaigns', Invariants::check($this->now));
        [$rows] = Campaigns::archive($this->now);
        $this->assertGreaterThan(0, $rows);
        $this->assertSame($rows, DB::table('promotion_stats')->count());
        // the archive is idempotent
        Campaigns::archive($this->now);
        $this->assertSame($rows, DB::table('promotion_stats')->count());
    }
}
