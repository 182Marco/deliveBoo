<?php

namespace Tests\Feature\Demo;

use App\Console\Commands\DemoCron;
use App\Demo\RunLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

// which tasks foodsy:cron runs (§9.8): by the last successful run of each task, in days of Zurich, with the
// frequencies of config/demo_data.php. A failed run does not count as done.
class CronDueTasksTest extends TestCase
{
    use RefreshDatabase;

    private function at(string $utc): Carbon
    {
        return Carbon::parse($utc, 'UTC');
    }

    public function testEverythingIsDueOnTheFirstRun()
    {
        $this->assertSame(['refresh' => true, 'prune' => true], DemoCron::due($this->at('2026-12-05 03:23:00')));
    }

    public function testFrequenciesFromTheConfig()
    {
        config(['demo_data.generate_every_days' => 3, 'demo_data.maintenance_every_days' => 7]);
        $this->travelTo($this->at('2026-12-05 03:23:00'));
        RunLog::record('refresh', true, 1);
        RunLog::record('prune', true, 1);

        $this->assertSame(['refresh' => false, 'prune' => false], DemoCron::due($this->at('2026-12-07 03:23:00')));
        $this->assertSame(['refresh' => true, 'prune' => false], DemoCron::due($this->at('2026-12-08 03:23:00')));
        $this->assertSame(['refresh' => true, 'prune' => true], DemoCron::due($this->at('2026-12-12 03:23:00')));
    }

    public function testAFailedRunStaysDue()
    {
        $this->travelTo($this->at('2026-12-05 03:23:00'));
        RunLog::record('refresh', true, 1);
        RunLog::record('prune', true, 1);
        $this->travelTo($this->at('2026-12-06 03:23:00'));
        RunLog::record('refresh', false, 1, [], 'RuntimeException');

        // the day after the failure the generation is still due (the last success is two days old)
        $this->assertTrue(DemoCron::due($this->at('2026-12-07 03:23:00'))['refresh']);
        // a run on the same day as the failure retries it, because the last success is from the day before
        $this->assertTrue(DemoCron::due($this->at('2026-12-06 08:00:00'))['refresh']);
    }
}
