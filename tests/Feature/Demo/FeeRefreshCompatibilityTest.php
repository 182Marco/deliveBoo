<?php

namespace Tests\Feature\Demo;

use App\Analytics\DataVersion;
use App\Analytics\FeeRevenue;
use App\Analytics\OrderMetrics;
use App\Analytics\Period;
use App\Demo\DemoGuard;
use App\Demo\DemoLock;
use App\Demo\DemoState;
use App\Platform\FeeAdvisor;
use App\Platform\FeeSchedule;
use App\PlatformFeeSetting;
use App\PlatformFeeTier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Demo\Concerns\DemoSnapshots;
use Tests\TestCase;

// The fees are the admin's configuration: no demo job (refresh, maintain, cron, visitors, reseeding) may touch them, and the
// dashboards and the Advisor must follow the data a refresh writes without waiting for a cache (.claude/plans/PIANO_FEE_PIATTAFORMA.md, step 18)
class FeeRefreshCompatibilityTest extends TestCase
{
    use DemoSnapshots, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['demo_data.refresh' => true, 'demo_data.instance' => false, 'demo_data.visitor_cleanup' => true]);
        DemoState::put('install', ['status' => DemoGuard::INSTALLED, 'mode' => 'install', 'profile' => 'test', 'epoch' => '2024-01-01', 'as_of' => '2026-11-23']);
        $this->travelTo(Carbon::parse('2026-12-05 19:40:00', 'UTC'));
        PlatformFeeSetting::first()->update(['model' => PlatformFeeSetting::COMBINED, 'max_effective_rate' => 0.3, 'min_margin_per_order' => 0.25]);
        FeeSchedule::forget();
    }

    private function fees(): array
    {
        return [PlatformFeeSetting::first()->only(['model', 'max_effective_rate', 'min_margin_per_order']),
            PlatformFeeTier::orderBy('id')->get(['id', 'kind', 'from_amount', 'to_amount', 'value', 'sort'])->toArray()];
    }

    public function testNoDemoJobChangesTheFeeConfiguration()
    {
        $before = $this->fees();
        foreach (['foodsy:demo:refresh', 'foodsy:demo:maintain', 'foodsy:demo:visitors', 'foodsy:cron'] as $command) {
            Artisan::call($command);
            $this->assertSame($before, $this->fees(), "{$command} changed the fees");
        }
        Artisan::call('foodsy:demo:reshape', ['--apply' => true]);
        $this->assertSame($before, $this->fees(), 'reshape changed the fees');
        $this->seed(); // the seeders are idempotent and never overwrite the admin's choice
        $this->assertSame($before, $this->fees(), 'seeding again changed the fees');
    }

    public function testTheAdvisorAndTheDashboardsFollowTheDaysARefreshWritesWithoutStaleCache()
    {
        $period = Period::make('2026-01-01', '2026-12-31');
        $ordersBefore = FeeAdvisor::run($period)['quality']['facts']['orders'];
        $feeBefore = OrderMetrics::summary($period)['fee']['fee'];
        $keyBefore = $period->cacheKey('platform');

        Artisan::call('foodsy:demo:refresh');
        $this->assertGreaterThan(0, DB::table('orders')->where('demo_key', 'like', 'live:%')->count());
        DataVersion::forget();

        $after = FeeAdvisor::run($period);
        $this->assertGreaterThan($ordersBefore, $after['quality']['facts']['orders'], 'the Advisor recalculates on the new dataset');
        $this->assertNotSame($keyBefore, $period->cacheKey('platform'), 'new data changes the cache key');
        $this->assertGreaterThan($feeBefore, OrderMetrics::summary($period)['fee']['fee']);
        $this->assertEqualsWithDelta(FeeRevenue::total($period)['fee'], OrderMetrics::summary($period)['fee']['fee'], 0.001);
    }

    public function testWhileAJobHoldsTheLockTheAdvisorSaysSoAndDoesNotRecommend()
    {
        $this->assertTrue(DemoLock::acquire('test-refresh', 5));
        $r = FeeAdvisor::run(Period::make('2024-01-01', '2026-11-23'));
        $this->assertSame('data_in_flux', $r['status']);
        $this->assertNull($r['recommendation']);
        $this->assertContains('data_in_flux', $r['quality']['reasons']);
        DemoLock::release('test-refresh');
    }

    public function testAnEmptyDatabaseIsNotAnError()
    {
        $this->emptyDatabase();
        $r = FeeAdvisor::run(Period::make('2024-01-01', '2026-11-23'));
        $this->assertSame('insufficient_data', $r['status']);
        $this->assertNull($r['recommendation']);
        $this->assertSame(0, $r['quality']['facts']['orders']);
        $this->assertSame('low', $r['quality']['reliability']);
    }
}
