<?php

namespace Tests\Feature\Demo;

use App\Demo\Continuation;
use App\Demo\DemoGuard;
use App\Demo\DemoLock;
use App\Demo\DemoState;
use App\Demo\RunLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// foodsy:demo:refresh, foodsy:demo:maintain, foodsy:demo:status (§9.4): guards, lock, run records, exit codes
class DemoCommandsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['demo_data.refresh' => true, 'demo_data.instance' => false]);
        $this->travelTo(Carbon::parse('2026-12-05 19:40:00', 'UTC'));
    }

    private function install(): void
    {
        DemoState::put('install', ['status' => DemoGuard::INSTALLED, 'mode' => 'install', 'profile' => 'test', 'epoch' => '2024-01-01', 'as_of' => '2026-11-23']);
    }

    private function liveOrders(): int
    {
        return DB::table('orders')->where('demo_key', 'like', Continuation::KEY_PREFIX.'%')->count();
    }

    public function testEveryCommandRefusesADatabaseThatIsNotAnInstalledDemo()
    {
        $this->artisan('foodsy:demo:refresh')->assertFailed();
        $this->artisan('foodsy:demo:maintain')->assertFailed();
        $this->artisan('foodsy:demo:status')->expectsOutputToContain('not an installed demo')->assertFailed();

        $this->install();
        config(['demo_data.refresh' => false]);
        $this->artisan('foodsy:demo:refresh')->assertFailed();
        $this->assertSame(0, $this->liveOrders());
    }

    public function testRefreshWritesTheMissingDaysOnceAndRecordsTheRun()
    {
        $this->install();

        $this->artisan('foodsy:demo:refresh')->expectsOutputToContain('Demo refreshed')->assertSuccessful();
        $written = $this->liveOrders();
        $this->assertGreaterThan(0, $written);
        $this->assertSame('2026-12-04', DemoState::get(Continuation::HORIZON));
        $run = RunLog::last('refresh');
        $this->assertTrue($run['ok']);
        $this->assertSame($written, $run['counts']['orders']);
        $this->assertNull(DemoLock::holder(), 'the lock is released');

        $this->artisan('foodsy:demo:refresh')->assertSuccessful();
        $this->assertSame($written, $this->liveOrders());
        $this->assertCount(2, RunLog::history());
    }

    public function testRefreshStopsAfterMaxDaysAndTheNextRunContinues()
    {
        $this->install();

        $this->artisan('foodsy:demo:refresh', ['--max-days' => 3])->assertSuccessful();
        $this->assertSame('2026-11-26', DemoState::get(Continuation::HORIZON));
        $this->artisan('foodsy:demo:refresh')->assertSuccessful();
        $this->assertSame('2026-12-04', DemoState::get(Continuation::HORIZON));
    }

    public function testABusyLockIsNotAnError()
    {
        $this->install();
        DemoLock::acquire('deploy');

        $this->artisan('foodsy:demo:refresh')->expectsOutputToContain('holds the lock')->assertSuccessful();

        $this->assertSame(0, $this->liveOrders());
        $this->assertNull(RunLog::last('refresh'));
    }

    public function testStatusTurnsRedWhenTheGenerationStops()
    {
        $this->install();
        $this->artisan('foodsy:demo:status')->expectsOutputToContain('never ran')->assertFailed();

        Artisan::call('foodsy:demo:refresh');
        Artisan::call('foodsy:demo:status', ['--json' => true]);
        $report = json_decode(Artisan::output(), true);
        $this->assertSame([], $report['problems']);
        $this->assertSame(0, $report['days_behind']);
        $this->assertSame(['cron', 'refresh', 'maintain', 'prune', 'visitors'], array_keys($report['last_runs']));
        $this->assertArrayHasKey('recent_orders', $report['invariants']);

        // GitHub stopped the workflow: five days later the status says so
        $this->travelTo(Carbon::parse('2026-12-10 19:40:00', 'UTC'));
        Artisan::call('foodsy:demo:status', ['--json' => true]);
        $report = json_decode(Artisan::output(), true);
        $this->assertSame(5, $report['days_behind']);
        $this->assertContains('last generation 5.0 days ago', $report['problems']);
    }

    public function testMaintainChecksTheInvariantsAndRecordsTheRun()
    {
        $this->install();
        Artisan::call('foodsy:demo:refresh');

        $this->artisan('foodsy:demo:maintain', ['--dry-run' => true])->expectsOutputToContain('recent_orders')->assertSuccessful();
        $this->assertNull(RunLog::last('maintain'), 'a dry run writes nothing');

        $this->artisan('foodsy:demo:maintain')->expectsOutputToContain('Demo maintained.')->assertSuccessful();
        $this->assertSame(0, DB::table('stats_monthly')->where('month', '2026-12')->count(), 'the current month is not closed');
        $this->assertGreaterThan(0, DB::table('stats_monthly')->where('month', '2026-11')->where('scope_key', 'all')->where('status', 'open')->count(), 'November is closed and aggregated');
        $this->assertTrue(RunLog::last('maintain')['ok']);

        // a demo order in the future breaks an invariant: maintain and status report it
        DB::table('orders')->where('demo_key', 'like', Continuation::KEY_PREFIX.'%')->limit(1)->update(['created_at' => '2027-01-01 12:00:00']);
        $this->artisan('foodsy:demo:maintain')->expectsOutputToContain('no_future')->assertFailed();
        $this->assertFalse(RunLog::last('maintain')['ok']);
        $this->artisan('foodsy:demo:status')->assertFailed();
    }

    public function testStatusReportsTheAggregatesAndTheSizeOfTheDatabase()
    {
        $this->install();
        Artisan::call('foodsy:demo:refresh');
        Artisan::call('foodsy:demo:maintain');

        Artisan::call('foodsy:demo:status', ['--json' => true]);
        $report = json_decode(Artisan::output(), true);
        $this->assertSame([], $report['problems']);
        $this->assertSame('2021-12', $report['aggregates']['frozen_until'], 'the 2021 history is older than 36 months');
        $this->assertSame('2023-12', $report['aggregates']['retention_from']);
        $this->assertGreaterThan(0, $report['size']['total_mb']);
        $this->assertArrayHasKey('orders', $report['size']['tables']);

        // the last measure is above the maximum: status turns red until the next measure is below
        config(['demo_data.db_max_mb' => 0.01]);
        $this->artisan('foodsy:demo:status')->expectsOutputToContain('above the maximum')->assertFailed();
    }
}
