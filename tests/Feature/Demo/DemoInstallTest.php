<?php

namespace Tests\Feature\Demo;

use App\Demo\DemoGuard;
use App\Demo\DemoLock;
use App\Demo\DemoState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Demo\Concerns\DemoSnapshots;
use Tests\TestCase;

// foodsy:demo:install (§9.15): only on an empty database, idempotent, resumable, reproducible
class DemoInstallTest extends TestCase
{
    use DemoSnapshots, RefreshDatabase;

    private const OPTIONS = ['--profile' => 'test', '--as-of' => '2026-11-23'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['demo_data.refresh' => true, 'demo_data.instance' => false]);
    }

    public function testInstallOnAnEmptyDatabaseEqualsTheSeedOfTheSameDay()
    {
        // the suite's database was seeded with SEED_AS_OF=2026-11-23 and the test profile
        $seeded = $this->snapshot();
        $this->emptyDatabase();

        $this->artisan('foodsy:demo:install', self::OPTIONS)->assertSuccessful();

        $this->assertSame($seeded, $this->snapshot());
        $install = DemoState::install();
        $this->assertSame(DemoGuard::INSTALLED, $install['status']);
        $this->assertSame(['2024-01-01', '2026-11-23', 'test', 'install'], [$install['epoch'], $install['as_of'], $install['profile'], $install['mode']]);
        $this->assertNull(DemoLock::holder(), 'the lock is released');
    }

    public function testWithoutADayTheHistoryEndsYesterdayAndNothingIsInTheFuture()
    {
        $seeded = $this->snapshot();
        $this->emptyDatabase();
        // installed in the morning of 24 November: the history ends on the 23rd, the last complete day
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-24 09:30:00', 'UTC'));

        $this->artisan('foodsy:demo:install', ['--profile' => 'test'])->assertSuccessful();

        $this->assertSame('2026-11-23', DemoState::install()['as_of']);
        $this->assertSame($seeded, $this->snapshot());
        $this->assertSame(0, DB::table('orders')->where('created_at', '>', now()->toDateTimeString())->count());
    }

    public function testRunningAgainChangesNothing()
    {
        $this->emptyDatabase();
        $this->artisan('foodsy:demo:install', self::OPTIONS)->assertSuccessful();
        $first = $this->snapshot();
        $marker = DemoState::install();

        $this->artisan('foodsy:demo:install', self::OPTIONS)->expectsOutputToContain('already installed')->assertSuccessful();

        $this->assertSame($first, $this->snapshot());
        $this->assertSame($marker, DemoState::install());
    }

    public function testAnInterruptedInstallResumesToTheSameResult()
    {
        $seeded = $this->snapshot();
        $this->emptyDatabase();

        // the seeders of DatabaseSeeder ran in their order up to the generated orders, then the job died
        DemoState::put('install', ['status' => DemoGuard::INSTALLING, 'mode' => 'install', 'profile' => 'test',
            'epoch' => '2024-01-01', 'as_of' => '2026-11-23', 'started_at' => now()->toIso8601String()]);
        foreach (['AllergensSeeder', 'DietaryTagsSeeder', 'IngredientsSeeder', 'UsersTableSeeder', 'TypesTableSeeder',
                     'RestaurantsTableSeeder', 'LegacyRestaurantDetailsSeeder', 'PlatesTableSeeder', 'LegacyPlateDetailsSeeder',
                     'DemoAccountsSeeder', 'OwnersSeeder', 'CatalogRestaurantsSeeder', 'MenusSeeder', 'PlateExtrasSeeder',
                     'OrdersTableSeeder', 'OrderHistorySeeder'] as $seeder) {
            Artisan::call('db:seed', ['--class' => "Database\\Seeders\\{$seeder}", '--force' => true]);
        }

        // resumed without options: profile and day come from the marker
        $this->artisan('foodsy:demo:install')->expectsOutputToContain('Resuming')->assertSuccessful();

        $this->assertSame($seeded, $this->snapshot());
        $this->assertSame(DemoGuard::INSTALLED, DemoState::install()['status']);
    }

    public function testResumeWithOtherOptionsIsRefused()
    {
        $this->emptyDatabase();
        DemoState::put('install', ['status' => DemoGuard::INSTALLING, 'profile' => 'test', 'epoch' => '2024-01-01', 'as_of' => '2026-11-23']);

        $this->artisan('foodsy:demo:install', ['--as-of' => '2026-12-01'])->assertFailed();
        $this->assertSame(0, DB::table('users')->count());
    }

    public function testRefusedOnADatabaseWithDataAndNoMarker()
    {
        $before = $this->snapshot();

        $this->artisan('foodsy:demo:install', self::OPTIONS)->assertFailed();

        $this->assertSame($before, $this->snapshot());
        $this->assertNull(DemoState::install());
    }

    public function testRefusedWhenSwitchedOffOrInAProductionThatIsNotADemo()
    {
        $this->emptyDatabase();

        config(['demo_data.refresh' => false]);
        $this->artisan('foodsy:demo:install', self::OPTIONS)->assertFailed();

        config(['demo_data.refresh' => true]);
        $this->app['env'] = 'production';
        $this->artisan('foodsy:demo:install', self::OPTIONS)->assertFailed();
        $this->app['env'] = 'testing';

        $this->assertSame(0, DB::table('users')->count());
        $this->assertNull(DemoState::install());
    }

    public function testRefusedWhileAnotherJobHoldsTheLock()
    {
        $this->emptyDatabase();
        DemoLock::acquire('cron');

        $this->artisan('foodsy:demo:install', self::OPTIONS)->assertFailed();

        $this->assertSame(0, DB::table('users')->count());
        $this->assertSame('cron', DemoLock::holder()['owner']);
    }
}
