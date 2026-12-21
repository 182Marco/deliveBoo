<?php

namespace Tests\Feature;

use App\Database\Copier;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// foodsy:db:copy copies the SOURCE onto the TARGET (all tables, the source is never written). The admin's fee
// configuration is not demo data: a target that already holds some is never replaced unless --overwrite-fees says so
// (.claude/plans/PIANO_FEE_PIATTAFORMA.md). Two file databases, so it runs on SQLite too.
class FeeCopyProtectionTest extends TestCase
{
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['fee_source', 'fee_target'] as $name) {
            $file = tempnam(sys_get_temp_dir(), 'foodsy-fee-').'.sqlite';
            touch($file);
            $this->files[$name] = $file;
            config(["database.connections.{$name}" => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => true]]);
            Artisan::call('migrate', ['--database' => $name, '--force' => true]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $name => $file) {
            DB::purge($name);
            @unlink($file);
        }
        parent::tearDown();
    }

    private function setting(string $connection, string $model): void
    {
        DB::connection($connection)->table('platform_fee_settings')->delete();
        DB::connection($connection)->table('platform_fee_settings')->insert(['model' => $model, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function model(string $connection): ?string
    {
        return DB::connection($connection)->table('platform_fee_settings')->value('model');
    }

    private function copier(): Copier
    {
        return new Copier('fee_source', 'fee_target', function () {});
    }

    public function testATargetWithFeeConfigurationIsNeverOverwrittenByDefault()
    {
        $this->setting('fee_source', 'legacy');
        $this->setting('fee_target', 'combined');   // what the admin chose on the target

        foreach ([false, true] as $truncate) {
            $problems = $this->copier()->preflight($this->copier()->tables(), $truncate);
            $this->assertNotEmpty(array_filter($problems, fn ($p) => str_contains($p, 'platform_fee_settings') && str_contains($p, 'overwrite-fees')), 'truncate='.var_export($truncate, true));
        }
        $this->assertSame('combined', $this->model('fee_target'));
        $this->assertSame('legacy', $this->model('fee_source'));
    }

    public function testOverwriteFeesReplacesThemAndNeverTouchesTheSource()
    {
        $this->setting('fee_source', 'fixed');
        $this->setting('fee_target', 'combined');
        DB::connection('fee_source')->table('platform_fee_tiers')->insert(['kind' => 'fixed', 'from_amount' => 0, 'to_amount' => null, 'value' => 1.25, 'sort' => 0, 'created_at' => now(), 'updated_at' => now()]);

        $copier = $this->copier()->overwriteFees();
        $this->assertSame([], $copier->preflight($copier->tables(), false));
        $copier->copy($copier->tables());

        $this->assertSame('fixed', $this->model('fee_target'));
        $this->assertSame(1, DB::connection('fee_target')->table('platform_fee_tiers')->count());
        $this->assertSame('fixed', $this->model('fee_source'));
    }

    public function testAnEmptyTargetNeedsNoFlag()
    {
        $this->setting('fee_source', 'progressive');
        $copier = $this->copier();
        $this->assertSame([], $copier->preflight($copier->tables(), false));
        $copier->copy($copier->tables());
        $this->assertSame('progressive', $this->model('fee_target'));
    }
}
