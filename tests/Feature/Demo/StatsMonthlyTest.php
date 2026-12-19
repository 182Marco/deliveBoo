<?php

namespace Tests\Feature\Demo;

use App\Analytics\Archive;
use App\Analytics\OrderMetrics;
use App\Analytics\Period;
use App\Analytics\RestaurantMetrics;
use App\Demo\DemoGuard;
use App\Demo\DemoState;
use App\Demo\MonthlyStats;
use App\Restaurant;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// The monthly aggregates (§9.12): equal to the metrics of the detail, idempotent, and the analytics read them for
// the frozen months so that freezing and pruning change no number that survives a month (step 7 of the plan).
class StatsMonthlyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['demo_data.refresh' => true, 'demo_data.others_keep_days' => 100000]);   // the sliding window of the other restaurants has its own test (DemoPruneOthersTest)
        DemoState::put('install', ['status' => DemoGuard::INSTALLED, 'mode' => 'install', 'profile' => 'test', 'epoch' => '2024-01-01', 'as_of' => '2026-11-23']);
    }

    private function owner(): User
    {
        return User::where('email', config('demo.accounts.restaurateur.email'))->firstOrFail();
    }

    private function partner(string $from, string $to, ?int $restaurantId = null): Period
    {
        return Period::forPartner(Request::create('/', 'GET', ['from' => $from, 'to' => $to]), $this->owner()->id, $restaurantId);
    }

    /** the demo owner's restaurant with most orders in a month (the test profile has a short history) */
    private function busiest(string $month): int
    {
        return (int) DB::table('orders')->whereIn('restaurant_id', $this->owner()->restaurants()->pluck('id'))
            ->where('created_at', '>=', "{$month}-01")->where('created_at', '<', MonthlyStats::start($month)->addMonth()->toDateString())
            ->groupBy('restaurant_id')->orderByRaw('COUNT(*) DESC')->orderBy('restaurant_id')->value('restaurant_id');
    }

    public function testEachRowEqualsTheMetricsOfTheDetail()
    {
        $this->travelTo(Carbon::parse('2026-12-05 10:00:00', 'UTC'));
        $restaurant = $this->busiest('2026-10');
        $rows = MonthlyStats::compute(['2026-10']);

        $cases = [
            "r:{$restaurant}" => $this->partner('2026-10-01', '2026-10-31', $restaurant),
            "o:{$this->owner()->id}" => $this->partner('2026-10-01', '2026-10-31'),
            'all' => Period::make('2026-10-01', '2026-10-31'),
        ];
        foreach ($cases as $key => $period) {
            $row = $rows["{$key}|2026-10"];
            $totals = OrderMetrics::totals($period);
            foreach (MonthlyStats::ORDER_FIELDS as $field) {
                $this->assertEquals($totals[$field], (float) $row[$field], "{$key} {$field}");
            }
            $this->assertSame($totals['customers'], $row['customers'], "{$key} customers");
            $this->assertGreaterThan(0, $row['gross_orders'], $key);

            $customers = OrderMetrics::customers($period, 'month')['points'][0];
            $this->assertSame($customers['new'], $row['new_customers'], "{$key} new customers");
            $rating = RestaurantMetrics::rating($period);
            $this->assertSame($rating['count'], $row['reviews'], "{$key} reviews");
            $this->assertEqualsWithDelta($rating['average'] ?? 0, $row['reviews'] ? $row['rating_sum'] / $row['reviews'] : 0, 0.005, "{$key} stars");
            $minutes = RestaurantMetrics::deliverySeries($period, 'month')[0]['minutes'];
            $this->assertSame($minutes, $row['delivered'] ? (int) round($row['delivery_minutes_sum'] / $row['delivered']) : null, "{$key} delivery");
            $this->assertMatchesRegularExpression('/^\d+:\d+\.\d\d$/', $row['checksum']);
        }

        // the restaurants of a month add up to the platform (distinct customers are the exception)
        $restaurants = array_filter($rows, fn ($r) => str_starts_with($r['scope_key'], 'r:'));
        $this->assertSame($rows['all|2026-10']['gross_orders'], array_sum(array_column($restaurants, 'gross_orders')));
    }

    public function testASecondUpkeepWritesTheSameRowsAndTheCurrentMonthStaysOut()
    {
        $this->travelTo(Carbon::parse('2026-12-05 10:00:00', 'UTC'));
        $snapshot = fn () => DB::table('stats_monthly')->orderBy('id')->get()
            ->map(fn ($r) => array_diff_key((array) $r, ['updated_at' => true]))->all();

        Artisan::call('foodsy:demo:maintain');
        $first = $snapshot();
        Artisan::call('foodsy:demo:maintain');

        $this->assertNotEmpty($first);
        $this->assertSame($first, $snapshot());
        $this->assertSame(0, DB::table('stats_monthly')->where('month', '2026-12')->count(), 'the current month is not closed');
        $this->assertSame(0, DB::table('stats_monthly')->where('status', MonthlyStats::FROZEN)->where('month', '>=', '2023-12')->count(),
            'nothing inside the 36 months is frozen');
        // the 2021 project history is older than 36 months: frozen, never pruned
        $this->assertGreaterThan(0, DB::table('stats_monthly')->where('status', MonthlyStats::FROZEN)->where('month', 'like', '2021-%')->count());
        $this->assertSame(DB::table('orders')->where('created_at', '<', '2022-01-01')->count(), DB::table('orders')->where('demo_key', 'like', 'legacy:%')->count());
    }

    public function testTheAnalyticsAreIdenticalAfterFreezingAndPruning()
    {
        // 36 months after October 2026: everything up to September 2026 leaves the window
        $this->travelTo(Carbon::parse('2029-10-15 10:00:00', 'UTC'));
        $restaurant = $this->busiest('2026-09');
        $city = Restaurant::whereKey($restaurant)->value('city');
        $periods = [
            'platform' => Period::make('2021-01-01', '2026-11-30'),
            'city' => Period::make('2025-01-01', '2026-11-30', $city),
            'group' => $this->partner('2025-06-01', '2026-11-30'),
            'restaurant' => $this->partner('2025-06-01', '2026-11-30', $restaurant),
        ];
        $read = function () use ($periods) {
            Cache::flush();
            $out = [];
            foreach ($periods as $name => $period) {
                $out[$name] = [
                    'totals' => array_diff_key(OrderMetrics::totals($period), ['customers' => true]),
                    'series' => OrderMetrics::series($period, 'month'),
                    'restaurants' => OrderMetrics::byRestaurant($period),
                    'zones' => OrderMetrics::zones($period),
                    'cuisines' => OrderMetrics::cuisines($period),
                    'rating' => RestaurantMetrics::rating($period),
                    'ratings' => RestaurantMetrics::ratings($period, 'month'),
                    'delivery' => RestaurantMetrics::deliverySeries($period, 'month'),
                    // only the months that leave the window: "new" in the detail months is the first order still stored;
                    // with a city or cuisine filter the customers of a frozen month are unknown (not additive)
                    'customers' => $name === 'city' ? null
                        : array_values(array_filter(OrderMetrics::customers($period, 'month')['points'], fn ($p) => $p['bucket'] < '2026-10')),
                ];
            }
            $out['table'] = array_map(fn ($r) => array_diff_key($r, ['customers' => true]),
                RestaurantMetrics::restaurants($periods['group'], $this->owner()->restaurants()->orderBy('id')->get(['id', 'name', 'slug'])));

            return $out;
        };
        $before = $read();
        $prunable = fn () => DB::table('orders')->whereNotNull('demo_key')->where('demo_key', 'not like', 'legacy:%')->where('created_at', '<', '2026-10-01')->count();
        $this->assertGreaterThan(20, $prunable());
        $this->assertGreaterThan(0, $before['restaurant']['totals']['gross_orders']);

        Artisan::call('foodsy:demo:maintain');

        $this->assertSame('2026-09', DB::table('stats_monthly')->where('status', MonthlyStats::FROZEN)->max('month'));
        $this->assertSame(0, DB::table('stats_monthly')->where('status', MonthlyStats::OPEN)->where('month', '<', '2026-10')->count());
        $this->assertSame('2026-10-01', Archive::boundary()->toDateString());
        $this->assertSame(0, $prunable());
        // money is summed in a different order by the detail and by the archive: equal to the cent, not to the last bit of a float
        $cents = function ($v) use (&$cents) { return is_array($v) ? array_map($cents, $v) : (is_float($v) ? round($v, 2) : $v); };
        $this->assertEquals($cents($before), $cents($read()));
        $this->assertTrue(Archive::covers($periods['group']));
        $this->assertFalse(Archive::covers(Period::make('2026-10-01', '2027-03-01')));
    }

    public function testTheChartsSayWhereOnlyMonthlyTotalsAreLeft()
    {
        $this->travelTo(Carbon::parse('2029-10-15 10:00:00', 'UTC'));
        Artisan::call('foodsy:demo:maintain');
        $owner = $this->owner();
        $note = e(__('platform.charts.archivedNote', ['date' => '2026-10-01']));

        $this->actingAs($owner)->get('/admin/stats?from=2026-06-01&to=2026-11-30')->assertOk()->assertSee($note, false);
        $this->actingAs($owner)->get('/admin/stats?from=2026-10-01&to=2026-11-30')->assertOk()->assertDontSee($note, false);
    }
}
