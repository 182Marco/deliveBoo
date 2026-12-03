<?php

namespace Tests\Feature\Demo;

use App\Demo\DemoLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

// foodsy:demo:lock (§9.15): what deploy.yml uses around the migrations. One holder at a time, a busy lock waits
// or fails, a dead holder's lock expires, release only by the holder. (Two real processes on MySQL: CI, not here.)
class DemoLockTest extends TestCase
{
    use RefreshDatabase;

    public function testDeployTakesWaitsAndReleasesTheLock()
    {
        $this->travelTo(Carbon::parse('2026-12-05 03:00:00', 'UTC'));

        $this->artisan('foodsy:demo:lock', ['action' => 'acquire', '--owner' => 'deploy-1'])->expectsOutputToContain('Lock acquired')->assertSuccessful();
        $this->artisan('foodsy:demo:lock', ['action' => 'status'])->expectsOutputToContain('Held by deploy-1')->assertSuccessful();
        // a second deploy, or a cron: busy
        $this->artisan('foodsy:demo:lock', ['action' => 'acquire', '--owner' => 'deploy-2'])->expectsOutputToContain('still held by deploy-1')->assertFailed();
        $this->assertFalse(DemoLock::acquire('cron:host:1'));
        // only the holder releases
        $this->artisan('foodsy:demo:lock', ['action' => 'release', '--owner' => 'deploy-2'])->expectsOutputToContain('nothing to release');
        $this->artisan('foodsy:demo:lock', ['action' => 'release', '--owner' => 'deploy-1'])->expectsOutputToContain('Released')->assertSuccessful();
        $this->assertTrue(DemoLock::acquire('cron:host:1'));
    }

    public function testTheLockOfADeadJobExpires()
    {
        $this->travelTo(Carbon::parse('2026-12-05 03:00:00', 'UTC'));
        $this->artisan('foodsy:demo:lock', ['action' => 'acquire', '--owner' => 'deploy-1', '--minutes' => 60])->assertSuccessful();

        $this->travelTo(Carbon::parse('2026-12-05 03:59:00', 'UTC'));
        $this->assertFalse(DemoLock::acquire('cron:host:1'));
        $this->travelTo(Carbon::parse('2026-12-05 04:01:00', 'UTC'));
        $this->assertTrue(DemoLock::acquire('cron:host:1'));
    }

    public function testBadUsage()
    {
        $this->artisan('foodsy:demo:lock', ['action' => 'grab'])->assertFailed();
        $this->artisan('foodsy:demo:lock', ['action' => 'acquire'])->expectsOutputToContain('--owner is required')->assertFailed();
    }
}
