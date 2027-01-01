<?php

namespace Tests\Feature\Platform;

use App\Analytics\DataVersion;
use App\Analytics\OrderMetrics;
use App\Analytics\Period;
use App\Analytics\RestaurantMetrics;
use App\Analytics\Tables;
use App\Platform\FeeSchedule;
use App\PlatformFeeSetting;
use App\Restaurant;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Concerns\SeededFixtures;
use Tests\TestCase;

// With every model, no dashboard shows a missing revenue (an em dash): totals, series, rankings, tables, the
// restaurant detail, the maps and the partner panel all use the same fee (.claude/plans/PIANO_FEE_PIATTAFORMA.md, step 9)
class FeeCompletenessTest extends TestCase
{
    use RefreshDatabase, SeededFixtures;

    private function model(string $model, ?float $cap = null): void
    {
        PlatformFeeSetting::first()->update(['model' => $model, 'max_effective_rate' => $cap]);
        FeeSchedule::forget();
        DataVersion::forget();
        Cache::flush();
    }

    public function testNoModelLeavesARevenueMissing()
    {
        $period = Period::make('2020-01-01', '2027-12-31');
        foreach (['legacy', 'fixed', 'progressive', 'combined'] as $model) {
            $this->model($model, $model === 'combined' ? 0.5 : null);
            $totals = OrderMetrics::totals($period);
            $this->assertNotNull($totals['revenue'], $model);
            $this->assertEqualsWithDelta($totals['completed_value'], $totals['revenue'] + $totals['net_after_fee'], 0.01, $model);

            foreach (['day', 'week', 'month'] as $unit) {
                foreach (OrderMetrics::series(Period::make('2026-09-01', '2026-11-23'), $unit)['points'] as $p) {
                    $this->assertNotNull($p['revenue'], "{$model} {$unit}");
                }
            }
            foreach ([OrderMetrics::restaurants($period, 'revenue', 500), OrderMetrics::zones($period), OrderMetrics::cuisines($period), Tables::zones($period, 'city', 'revenue', 'desc')] as $rows) {
                $this->assertNotEmpty($rows);
                foreach ($rows as $row) {
                    $this->assertNotNull($row['revenue'], $model);
                }
            }
            foreach (Tables::restaurants($period, '', 'gross_value', 'desc') as $row) {
                $this->assertNotNull($row['revenue'], $model);
            }
            foreach (Tables::periods($period, 'month') as $row) {
                $this->assertNotNull($row['revenue'], $model);
            }
            // the restaurants add up to the total
            // (each restaurant is rounded to the cent, so allow half a cent per row)
            $rows = OrderMetrics::restaurants($period, 'revenue', 5000);
            $this->assertEqualsWithDelta($totals['revenue'], array_sum(array_column($rows, 'revenue')), 0.005 * count($rows) + 0.01, $model);
        }
    }

    public function testEveryBackofficePageRendersWithoutMissingRevenueForEveryModel()
    {
        $admin = User::where('email', config('demo.accounts.admin.email'))->firstOrFail();
        $busiest = \App\Order::where('status', 'paid')->selectRaw('restaurant_id, COUNT(*) n')->groupBy('restaurant_id')->orderByDesc('n')->value('restaurant_id');
        foreach (['fixed', 'progressive', 'combined'] as $model) {
            $this->model($model);
            $this->actingAs($admin);
            foreach (['/platform/maps', '/platform/charts', '/platform/tables/restaurants', '/platform/tables/zones', '/platform/tables/periods', "/platform/tables/restaurants/{$busiest}"] as $url) {
                $html = $this->get($url.(str_contains($url, '?') ? '&' : '?').'from=2020-01-01&to=2027-12-31')->assertOk()->getContent();
                $this->assertStringNotContainsString('€0.00 </x', $html);
            }
            $this->get("/platform/tables/restaurants/{$busiest}?from=2020-01-01&to=2027-12-31")->assertOk()->assertDontSee('>–<', false);
        }
    }

    public function testThePartnerSeesTheFeesFirstReadOnlyAndRecalculatedFigures()
    {
        $owner = $this->owner();
        $period = Period::forPartner(Request::create('/', 'GET', ['from' => '2020-01-01', 'to' => '2027-12-31']), $owner->id);
        $this->actingAs($owner);

        $this->model('legacy');
        $legacy = OrderMetrics::totals($period);
        // one rounding to the cent per restaurant and month (PIANO_FEE_UX §00.1): the bound is half a cent for each of them
        $months = count(\App\Analytics\FeeRevenue::restaurantMonths($period));
        $this->assertEqualsWithDelta($legacy['completed_value'] * 0.25, $legacy['revenue'], 0.005 * $months + 0.005);

        $this->model('combined', 0.3);
        $page = $this->get('/admin/stats?from=2020-01-01&to=2027-12-31')->assertOk();
        $page->assertSee(__('partner.fees.title'))->assertSee(__('partner.stats.kpi.net'))->assertSee(__('platform.fees.fixed.title'))
            ->assertDontSee('data-fee-edit', false)->assertDontSee('route', false);
        $html = $page->getContent();
        // the fees come first: before the filters and the KPIs
        $this->assertLessThan(strpos($html, 'plat-kpis'), strpos($html, 'partnerFeesTitle'));
        $this->assertNotEquals($legacy['revenue'], OrderMetrics::totals($period)['revenue']);
        foreach (RestaurantMetrics::restaurants($period, Restaurant::where('user_id', $owner->id)->get(['id', 'name', 'slug'])) as $row) {
            $this->assertNotNull($row['revenue']);
            $this->assertNotNull($row['net_after_fee']);
        }

        // read-only: the partner has no way to change a fee
        $this->put('/platform/fees/model', ['model' => 'legacy'])->assertRedirect('/admin');
        $this->assertSame('combined', PlatformFeeSetting::first()->model);
    }
}
