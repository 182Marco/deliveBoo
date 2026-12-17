<?php

namespace Tests\Feature\Demo;

use App\Demo\Campaigns;
use App\Demo\Continuation;
use App\Demo\DemoGuard;
use App\Demo\DemoState;
use App\Demo\Invariants;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

// Levels L2 and L3 of §11.2 for the campaigns: the offers on the live days are the same whether they are written in one run,
// day by day or hour by hour, and (group time-travel, run by hand) years of daily runs keep the campaigns in their states,
// the volumes bounded and the prices coherent.
class DemoCampaignsTimeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['demo_data.refresh' => true, 'demo_data.instance' => false, 'demo_data.cron_retry_seconds' => [0, 0]]);
        DemoState::put('install', ['status' => DemoGuard::INSTALLED, 'mode' => 'install', 'profile' => 'test', 'epoch' => '2024-01-01', 'as_of' => '2026-11-23']);
    }

    private function runAt(string $utc): void
    {
        CarbonImmutable::setTestNow($utc);
        try {
            $now = CarbonImmutable::parse($utc, 'UTC');
            Continuation::forInstalled()->run($now);
            Campaigns::run($now);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    /** the offers of the whole database, by natural keys */
    private function offers(): array
    {
        return [
            'orders' => DB::table('orders')->where('demo_key', 'like', 'live:%')->orderBy('demo_key')->get(['demo_key', 'price', 'subtotal', 'discount'])->map(fn ($o) => (array) $o)->all(),
            'uses' => DB::table('promotion_redemptions')->orderBy('demo_key')->get(['demo_key', 'discount', 'eligible_subtotal', 'first_order', 'served_at'])->map(fn ($o) => (array) $o)->all(),
            'campaigns' => DB::table('promotions')->orderBy('demo_key')->get(['demo_key', 'status', 'starts_at', 'ends_at', 'redemptions_count', 'discount_total'])->map(fn ($o) => (array) $o)->all(),
        ];
    }

    public function testOffersAreTheSameInOneRunDailyRunsAndHourlyRuns()
    {
        DB::beginTransaction();
        $this->runAt('2026-12-05 19:40:00');
        $once = $this->offers();
        DB::rollBack();

        $this->assertSame(0, DB::table('promotion_redemptions')->count(), 'clean start');
        foreach (['2026-11-24 08:05:00', '2026-11-25 21:10:00', '2026-11-28 12:00:00'] as $at) {
            $this->runAt($at);
        }
        for ($h = 0; $h <= 18; $h++) {
            $this->runAt(sprintf('2026-12-05 %02d:17:00', $h));
        }
        $this->runAt('2026-12-05 19:40:00');

        $this->assertEquals($once, $this->offers());
        $this->assertNotEmpty($once['campaigns']);
        $this->assertSame(
            array_sum(array_column($once['campaigns'], 'redemptions_count')), count($once['uses']),
            'the counter of a campaign is its uses',
        );
    }

    #[Group('time-travel')]
    public function testYearsOfDailyRunsKeepTheCampaignsInTheirStates()
    {
        $years = (int) (getenv('TIME_TRAVEL_YEARS') ?: 2);
        $day = CarbonImmutable::parse('2026-11-24', 'UTC');
        $end = $day->addYears($years);
        $failing = [];
        for ($i = 0; $day < $end; $day = $day->addDay(), $i++) {
            Carbon::setTestNow($day->setTime(19, 40));
            Artisan::call('foodsy:cron');
            if (in_array('campaigns', Invariants::failing(Invariants::check($day->setTime(19, 40))), true)) {
                $failing[] = $day->toDateString();
            }
        }
        Carbon::setTestNow();

        $this->assertSame([], $failing, 'days on which the campaigns were not in their expected states');
        $this->assertSame(0, DB::table('orders')->whereNotNull('subtotal')->whereRaw('ABS(subtotal - discount - price) > 0.005')->count(), 'price = subtotal - discount');
        $this->assertSame(
            (int) DB::table('promotions')->where('demo_key', 'like', 'camp:%')->sum('redemptions_count'),
            DB::table('promotion_redemptions')->where('demo_key', 'like', 'use:%')->count(),
            'the counter of each campaign is its uses',
        );
        $this->assertSame(0, DB::table('promotions')->where('demo_key', 'like', 'camp:%')->count() - DB::table('promotions')->where('demo_key', 'like', 'camp:%')->distinct()->count('demo_key'));
        $this->assertGreaterThan(0, DB::table('promotion_stats')->count());
    }
}
