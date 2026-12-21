<?php

namespace Tests\Feature\Demo;

use App\Analytics\DataVersion;
use App\Analytics\FeeRevenue;
use App\Analytics\OrderMetrics;
use App\Analytics\Period;
use App\Demo\DemoGuard;
use App\Demo\DemoState;
use App\Platform\FeeSchedule;
use App\PlatformFeeSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

// Fees over months frozen by the demo upkeep (.claude/plans/PIANO_FEE_PIATTAFORMA.md, step 5): the progressive part
// survives exactly, the fixed part is an estimate and says so; the admin's fee configuration is untouched by the upkeep.
class FeeFrozenMonthsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['demo_data.refresh' => true, 'demo_data.others_keep_days' => 100000]);
        DemoState::put('install', ['status' => DemoGuard::INSTALLED, 'mode' => 'install', 'profile' => 'test', 'epoch' => '2024-01-01', 'as_of' => '2026-11-23']);
    }

    private function model(string $model): void
    {
        PlatformFeeSetting::first()->update(['model' => $model]);
        FeeSchedule::forget();
        DataVersion::forget();
        Cache::flush();
    }

    public function testProgressiveFeesAreExactAcrossFreezingAndFixedFeesAreFlaggedAsEstimates()
    {
        $this->travelTo(Carbon::parse('2029-10-15 10:00:00', 'UTC'));
        $period = Period::make('2021-01-01', '2026-11-30');

        $this->model(PlatformFeeSetting::PROGRESSIVE);
        $before = OrderMetrics::totals($period)['revenue'];
        $this->assertGreaterThan(0, $before);
        $this->assertFalse(FeeRevenue::total($period)['estimated']);

        $this->model(PlatformFeeSetting::COMBINED);
        $this->assertFalse(FeeRevenue::total($period)['estimated']);

        $settings = PlatformFeeSetting::first()->only(['model', 'max_effective_rate', 'min_margin_per_order']);
        $tiers = \App\PlatformFeeTier::orderBy('id')->get(['kind', 'from_amount', 'to_amount', 'value'])->toArray();

        Artisan::call('foodsy:demo:maintain');   // freezes and prunes the months that left the 36 months

        // the admin's configuration is exactly as it was
        $this->assertSame($settings, PlatformFeeSetting::first()->only(['model', 'max_effective_rate', 'min_margin_per_order']));
        $this->assertSame($tiers, \App\PlatformFeeTier::orderBy('id')->get(['kind', 'from_amount', 'to_amount', 'value'])->toArray());

        $this->model(PlatformFeeSetting::PROGRESSIVE);
        $this->assertEqualsWithDelta($before, OrderMetrics::totals($period)['revenue'], 0.05, 'progressive part is exact on frozen months');
        $this->assertFalse(FeeRevenue::total($period)['estimated']);

        $this->model(PlatformFeeSetting::COMBINED);
        $total = FeeRevenue::total($period);
        $this->assertTrue($total['estimated'], 'the fixed part of frozen months is an estimate and is flagged');
        $this->assertSame('combined', OrderMetrics::summary($period)['fee']['model']);
        $this->assertTrue(OrderMetrics::summary($period)['fee']['estimated']);
    }
}
