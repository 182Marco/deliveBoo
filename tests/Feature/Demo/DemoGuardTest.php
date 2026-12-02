<?php

namespace Tests\Feature\Demo;

use App\Demo\DemoGuard;
use App\Demo\DemoState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

// The three safety layers of the demo data (§9.7) and the database states of §9.15
class DemoGuardTest extends TestCase
{
    use RefreshDatabase;

    private const ACTIONS = [DemoGuard::INSTALL, DemoGuard::ADOPT, DemoGuard::REFRESH, DemoGuard::VISITORS];

    protected function setUp(): void
    {
        parent::setUp();
        config(['demo_data.refresh' => true, 'demo_data.instance' => false, 'demo_data.visitor_cleanup' => false]);
    }

    private function allowed(): array
    {
        return array_values(array_filter(self::ACTIONS, fn ($action) => DemoGuard::allows($action)));
    }

    private function mark(string $status): void
    {
        DemoState::put('install', ['status' => $status, 'epoch' => '2024-01-01', 'as_of' => '2026-11-23']);
    }

    private function inProduction(callable $check): void
    {
        $env = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            $check();
        } finally {
            $this->app['env'] = $env;
        }
    }

    public function testSwitchOffRefusesEverything()
    {
        config(['demo_data.refresh' => false]);
        $this->mark(DemoGuard::INSTALLED);

        $this->assertSame([], $this->allowed());
        $this->assertStringContainsString('DEMO_DATA_REFRESH', DemoGuard::denial(DemoGuard::REFRESH));
    }

    public function testPopulatedDatabaseWithoutMarkerCanOnlyBeAdopted()
    {
        $this->assertSame(DemoGuard::UNMARKED, DemoGuard::state());
        $this->assertSame([DemoGuard::ADOPT], $this->allowed());
    }

    public function testEmptyDatabaseCanOnlyBeInstalled()
    {
        foreach (['order_plate', 'reviews', 'orders', 'users'] as $table) {
            DB::table($table)->delete();
        }

        $this->assertSame(DemoGuard::EMPTY, DemoGuard::state());
        $this->assertSame([DemoGuard::INSTALL], $this->allowed());
    }

    public function testInterruptedInstallCanOnlyBeResumed()
    {
        $this->mark(DemoGuard::INSTALLING);

        $this->assertSame(DemoGuard::INSTALLING, DemoGuard::state());
        $this->assertSame([DemoGuard::INSTALL], $this->allowed());
    }

    public function testInstalledDemoRefreshesButNeverReinstalls()
    {
        $this->mark(DemoGuard::INSTALLED);

        $this->assertSame([DemoGuard::REFRESH], $this->allowed());

        // the visitor cleanup needs a demo instance and its own switch
        config(['demo_data.visitor_cleanup' => true]);
        $this->assertFalse(DemoGuard::allows(DemoGuard::VISITORS));
        config(['demo_data.instance' => true]);
        $this->assertTrue(DemoGuard::allows(DemoGuard::VISITORS));
    }

    public function testProductionNeedsADeclaredDemoInstance()
    {
        $this->mark(DemoGuard::INSTALLED);

        $this->inProduction(function () {
            $this->assertSame([], $this->allowed());
            $this->assertStringContainsString('DEMO_INSTANCE', DemoGuard::denial(DemoGuard::REFRESH));

            config(['demo_data.instance' => true]);
            $this->assertSame([DemoGuard::REFRESH], $this->allowed());
        });
    }

    public function testAdoptIsNeverAllowedInProduction()
    {
        config(['demo_data.instance' => true]);

        $this->inProduction(fn () => $this->assertSame([], $this->allowed()));
        $this->assertSame([DemoGuard::ADOPT], $this->allowed());
    }

    public function testPendingMigrationsBlockEveryAction()
    {
        $dir = storage_path('framework/testing/demo-guard-migrations');
        File::ensureDirectoryExists($dir);
        File::put($dir.'/2099_01_01_000000_future_change.php', '<?php return null;');
        $this->app['migrator']->path($dir);
        $this->mark(DemoGuard::INSTALLED);

        try {
            $this->assertSame(['2099_01_01_000000_future_change'], DemoGuard::pendingMigrations());
            $this->assertSame(DemoGuard::SCHEMA_PENDING, DemoGuard::state());
            $this->assertSame([], $this->allowed());
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function testUnknownActionsAreRefused()
    {
        $this->mark(DemoGuard::INSTALLED);

        $this->assertFalse(DemoGuard::allows('wipe'));
    }
}
