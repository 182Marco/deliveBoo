<?php

namespace Tests\Feature\Demo;

use App\Console\Commands\DemoCron;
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

// foodsy:cron (§9.8, step 9): the tasks that are due by days of Zurich (late runs, DST), catch-up after a pause in
// one run, nothing to do on a database that is not an installed demo or with migrations pending, retries on an
// unreachable database, exit 1 when a task fails, exit 0 with a busy lock.
class DemoCronTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['demo_data.refresh' => true, 'demo_data.instance' => false, 'demo_data.cron_retry_seconds' => [0, 0]]);
    }

    private function install(): void
    {
        DemoState::put('install', ['status' => DemoGuard::INSTALLED, 'mode' => 'install', 'profile' => 'test', 'epoch' => '2024-01-01', 'as_of' => '2026-11-23']);
    }

    private function cron(string $utc): string
    {
        $this->travelTo(Carbon::parse($utc, 'UTC'));
        Artisan::call('foodsy:cron');

        return Artisan::output();
    }

    public function testTheTasksRunWhenTheyAreDue()
    {
        $this->install();

        // first run: everything is due (evening: the invariants of the small test profile hold, as in DemoCommandsTest)
        $out = $this->cron('2026-12-05 19:40:00');
        $this->assertStringContainsString('Due: refresh, prune, daily upkeep.', $out);
        foreach (['cron', 'refresh', 'maintain', 'prune'] as $task) {
            $this->assertTrue(RunLog::last($task)['ok'], $task);
        }
        $this->assertSame('2026-12-04', DemoState::get(Continuation::HORIZON));

        // a manual run later the same day of Zurich: only the upkeep
        $this->assertStringContainsString('Due: daily upkeep.', $this->cron('2026-12-05 22:50:00'));
        // the next day, even if GitHub starts it early or late: the generation again, not the pruning
        $out = $this->cron('2026-12-06 05:59:00');
        $this->assertStringContainsString('Due: refresh, daily upkeep.', $out);
        $this->assertStringContainsString('pruning     not due', $out);
        $this->assertSame('2026-12-05', DemoState::get(Continuation::HORIZON));
        // seven days after the last pruning
        $this->assertStringContainsString('Due: refresh, daily upkeep.', $this->cron('2026-12-11 19:40:00'));
        $this->assertStringContainsString('Due: refresh, prune, daily upkeep.', $this->cron('2026-12-12 19:40:00'));
    }

    public function testDaysOfZurichAcrossTheChangeOfTime()
    {
        $this->install();
        // 04:23 in Zurich on both days: 03:23 UTC in winter time, 02:23 UTC in summer time (28 March 2027)
        $this->travelTo(Carbon::parse('2027-03-27 03:23:00', 'UTC'));
        RunLog::record('refresh', true, 1);
        RunLog::record('prune', true, 1);
        $this->assertSame(['refresh' => true, 'prune' => false], DemoCron::due(Carbon::parse('2027-03-28 02:23:00', 'UTC')));
        // 23:30 UTC on the 27th is already the 28th in Zurich
        $this->assertSame(['refresh' => true, 'prune' => false], DemoCron::due(Carbon::parse('2027-03-27 23:30:00', 'UTC')));
        $this->assertSame(['refresh' => false, 'prune' => false], DemoCron::due(Carbon::parse('2027-03-27 22:30:00', 'UTC')));
        $this->assertSame(['refresh' => true, 'prune' => true], DemoCron::due(Carbon::parse('2027-04-03 02:23:00', 'UTC')));
    }

    public function testAPauseIsCaughtUpInOneRun()
    {
        $this->install();
        $this->cron('2026-12-05 19:40:00');
        $before = DB::table('orders')->where('demo_key', 'like', Continuation::KEY_PREFIX.'%')->count();

        // GitHub disabled the workflow for ten days
        $out = $this->cron('2026-12-15 19:40:00');

        $this->assertStringContainsString('Due: refresh, prune, daily upkeep.', $out);
        $this->assertSame('2026-12-14', DemoState::get(Continuation::HORIZON));
        $this->assertGreaterThan($before, DB::table('orders')->where('demo_key', 'like', Continuation::KEY_PREFIX.'%')->count());
        $this->assertTrue(RunLog::last('refresh')['ok']);
        $this->assertTrue(RunLog::last('prune')['ok']);
    }

    public function testNothingToDoOnADatabaseThatIsNotAnInstalledDemo()
    {
        $this->travelTo(Carbon::parse('2026-12-05 03:23:00', 'UTC'));
        $this->artisan('foodsy:cron')->expectsOutputToContain('Nothing to do: The database is not an installed demo')->assertSuccessful();
        $this->assertNull(RunLog::last('cron'));

        // a deploy is migrating: skip, the next day catches up
        $this->install();
        DB::table('migrations')->where('migration', 'like', '2026_12_03%')->delete();
        $this->artisan('foodsy:cron')->expectsOutputToContain('Migrations pending')->assertSuccessful();
        $this->assertNull(RunLog::last('cron'));
    }

    public function testSwitchedOffIsAnErrorOnlyOnThePublicDemo()
    {
        $this->install();
        config(['demo_data.refresh' => false]);
        // development: switched off is a normal state
        $this->artisan('foodsy:cron')->expectsOutputToContain('Nothing to do: Demo data is switched off')->assertSuccessful();

        // production without DEMO_INSTANCE (not the public demo): still nothing to do
        $this->app->detectEnvironment(fn () => 'production');
        $this->artisan('foodsy:cron')->expectsOutputToContain('Nothing to do')->assertSuccessful();

        // the public demo: red job, nothing written
        config(['demo_data.instance' => true]);
        $this->artisan('foodsy:cron')->expectsOutputToContain('switched off on the public demo instance')->assertFailed();
        $this->assertNull(RunLog::last('cron'));
    }

    public function testABusyLockIsNotAnError()
    {
        $this->install();
        DemoLock::acquire('deploy-42');

        $this->artisan('foodsy:cron')->expectsOutputToContain('Another demo job holds the lock')->assertSuccessful();
        $this->assertNull(RunLog::last('cron'));
    }

    public function testAFailingTaskFailsTheRun()
    {
        $this->install();
        $this->cron('2026-12-05 19:40:00');
        DB::table('orders')->where('demo_key', 'like', Continuation::KEY_PREFIX.'%')->limit(1)->update(['created_at' => '2027-01-01 12:00:00']);

        $this->travelTo(Carbon::parse('2026-12-06 19:40:00', 'UTC'));
        $this->artisan('foodsy:cron')->expectsOutputToContain('no_future')->assertFailed();
        $this->assertFalse(RunLog::last('cron')['ok']);
        $this->assertNull(DemoLock::holder(), 'the lock is released');
    }

    public function testAnUnreachableDatabaseIsRetriedThenFails()
    {
        $default = config('database.default');
        config(['database.connections.unreachable' => ['driver' => 'sqlite', 'database' => '/nonexistent/dir/foodsy.sqlite', 'prefix' => '']]);
        config(['database.default' => 'unreachable']);
        try {
            $this->artisan('foodsy:cron')
                ->expectsOutputToContain('Database unreachable, retrying in 0 s.')
                ->expectsOutputToContain('Database unreachable after 3 attempts')
                ->assertFailed();
        } finally {
            config(['database.default' => $default]);
        }
    }
}
