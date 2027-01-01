<?php

namespace Tests\Feature\Platform;

use App\Analytics\DataVersion;
use App\Analytics\OrderMetrics;
use App\Analytics\Period;
use App\Platform\FeeSchedule;
use App\PlatformFeeSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// The dashboards' revenue = the fee of FeeSchedule per restaurant and month (.claude/plans/PIANO_FEE_PIATTAFORMA.md, step 4)
class FeeRevenueTest extends TestCase
{
    use RefreshDatabase;

    private function use(string $model, ?float $cap = null): void
    {
        PlatformFeeSetting::first()->update(['model' => $model, 'max_effective_rate' => $cap]);
        FeeSchedule::forget();
        DataVersion::forget();
    }

    private function period(): Period
    {
        return Period::make('2020-01-01', '2027-12-31');
    }

    /** the same fee computed in PHP order by order, independent of the SQL used by the dashboards */
    private function expected(string $model, ?float $cap = null): float
    {
        $this->use($model, $cap);
        $schedule = FeeSchedule::load();
        $groups = [];
        foreach (DB::table('orders')->where('status', 'paid')->where('fulfillment_status', 'delivered')->whereNotNull('restaurant_id')
            ->get(['restaurant_id', 'price', 'created_at']) as $o) {
            $groups[$o->restaurant_id.'|'.substr((string) $o->created_at, 0, 7)][] = (float) $o->price;
        }
        $total = 0.0;
        foreach ($groups as $prices) {
            $total += $schedule->monthFeeForOrders(array_sum($prices), $prices);
        }

        return round($total, 2);
    }

    public function testThePercentageIsTheRateOfEachRestaurantMonth()
    {
        $this->use(PlatformFeeSetting::LEGACY);
        $totals = OrderMetrics::totals($this->period());
        $this->assertGreaterThan(0, $totals['completed_value']);
        // the same rule as every other model: one rounding to the cent per restaurant and month
        $months = count(\App\Analytics\FeeRevenue::restaurantMonths($this->period()));
        $this->assertEqualsWithDelta($totals['completed_value'] * 0.25, $totals['revenue'], 0.005 * $months + 0.005);
    }

    public function testEveryModelMatchesTheFeeComputedOrderByOrder()
    {
        foreach ([PlatformFeeSetting::FIXED, PlatformFeeSetting::PROGRESSIVE, PlatformFeeSetting::COMBINED] as $model) {
            Cache::flush();
            $expected = $this->expected($model);
            $this->assertGreaterThan(0, $expected, $model);
            $this->assertEqualsWithDelta($expected, OrderMetrics::totals($this->period())['revenue'], 0.05, $model);
        }
    }

    public function testTheCapLimitsTheEffectiveRateOfEveryRestaurantMonth()
    {
        $uncapped = $this->expected(PlatformFeeSetting::COMBINED);
        Cache::flush();
        $capped = $this->expected(PlatformFeeSetting::COMBINED, 0.02);
        $this->assertLessThan($uncapped, $capped);
        $totals = OrderMetrics::totals($this->period());
        $this->assertEqualsWithDelta($capped, $totals['revenue'], 0.05);
        $this->assertLessThanOrEqual($totals['completed_value'] * 0.02 + 0.05, $totals['revenue']);
    }

    public function testChangingTheFeesNeverShowsAStaleCache()
    {
        $this->use(PlatformFeeSetting::LEGACY);
        $legacy = OrderMetrics::totals($this->period())['revenue'];   // now cached
        $this->use(PlatformFeeSetting::FIXED);
        $this->assertNotEquals($legacy, OrderMetrics::totals($this->period())['revenue']);
    }

    public function testSeriesAndRankingsAddUpToTheTotal()
    {
        $this->use(PlatformFeeSetting::COMBINED);
        $period = $this->period();
        $total = OrderMetrics::totals($period)['revenue'];
        $series = array_sum(array_column(OrderMetrics::series($period, 'month')['points'], 'revenue'));
        $byRestaurant = array_sum(array_column(OrderMetrics::restaurants($period, 'revenue', 1000), 'revenue'));
        $this->assertEqualsWithDelta($total, $series, 0.05);
        $this->assertEqualsWithDelta($total, $byRestaurant, 0.05);
    }
}
