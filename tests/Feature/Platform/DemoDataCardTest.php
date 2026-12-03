<?php

namespace Tests\Feature\Platform;

use App\Demo\DemoGuard;
use App\Demo\DemoState;
use App\Demo\RunLog;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

// card «Demo data» of /platform (§9.8, «Segnalazione»): days since the last successful generation, red after
// demo_data.stale_after_days; absent on a database that is not an installed demo.
class DemoDataCardTest extends TestCase
{
    use RefreshDatabase;

    private function page(): string
    {
        return $this->actingAs(User::where('role', User::ADMIN)->firstOrFail())->withoutVite()
            ->get('/platform/maps')->assertOk()->getContent();
    }

    public function testNoCardWithoutAnInstalledDemo()
    {
        $this->assertStringNotContainsString('plat-demo-data', $this->page());
    }

    public function testFreshThenStale()
    {
        DemoState::put('install', ['status' => DemoGuard::INSTALLED, 'as_of' => '2026-11-23']);
        $this->travelTo(Carbon::parse('2026-12-05 03:23:00', 'UTC'));
        RunLog::record('refresh', true, 1);

        $page = $this->page();
        $this->assertStringContainsString('Last update: today', $page);
        $this->assertStringContainsString('ui-notice--success', $page);

        $this->travelTo(Carbon::parse('2026-12-09 12:00:00', 'UTC'));
        $this->assertStringContainsString('Last update: 4 days ago', $this->page());

        $this->travelTo(Carbon::parse('2026-12-10 12:00:00', 'UTC'));
        $page = $this->page();
        $this->assertStringContainsString('Last update: 5 days ago', $page);
        $this->assertStringContainsString('ui-notice--error', $page);
        $this->assertStringContainsString('re-enable the workflow', $page);
        // the Charts tab shows it too
        $this->get('/platform/charts')->assertOk()->assertSee('Last update: 5 days ago');
    }
}
