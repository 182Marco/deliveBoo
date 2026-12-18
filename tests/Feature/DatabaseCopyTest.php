<?php

namespace Tests\Feature;

use App\Database\Copier;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// The copy tool of the MySQL <-> PostgreSQL migration (App\Database\Copier, foodsy:db:copy), tried here between the seeded test
// database and a second, empty SQLite file: same schema from the migrations, every table copied, then compared row by row.
// The real engines are exercised by the rehearsal (deploy/README.md); this keeps the tool itself from regressing.
class DatabaseCopyTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        // `migrate --database=...` purges connections, which wipes an in-memory SQLite source: the test needs a real server
        // as the source (the PostgreSQL job of the CI, or MySQL locally)
        if (config('database.connections.'.config('database.default').'.driver') === 'sqlite') {
            $this->markTestSkipped('needs a MySQL or PostgreSQL source database');
        }
        $this->file = tempnam(sys_get_temp_dir(), 'foodsy-copy-').'.sqlite';
        touch($this->file);
        config(['database.connections.copy_target' => ['driver' => 'sqlite', 'database' => $this->file, 'prefix' => '', 'foreign_key_constraints' => true]]);
        Artisan::call('migrate', ['--database' => 'copy_target', '--force' => true]);
    }

    protected function tearDown(): void
    {
        if (isset($this->file)) {
            DB::purge('copy_target');
            @unlink($this->file);
        }
        parent::tearDown();
    }

    private function copier(array &$log): Copier
    {
        return new Copier(config('database.default'), 'copy_target', function (string $line) use (&$log) { $log[] = $line; });
    }

    public function testCopyThenVerifyPasses(): void
    {
        $log = [];
        $copier = $this->copier($log);
        $this->assertSame([], $copier->preflight($copier->tables(), false));

        $result = $copier->copyAndVerify($copier->tables());

        $this->assertTrue($result['ok'], implode("\n", $result['report']));
        $this->assertSame(DB::table('orders')->count(), DB::connection('copy_target')->table('orders')->count());
        $this->assertGreaterThan(0, DB::connection('copy_target')->table('plates')->count());
    }

    public function testVerifyNoticesAChangeOfOneCentAndOfOneCharacter(): void
    {
        $log = [];
        $copier = $this->copier($log);
        $copier->copyAndVerify($copier->tables());
        $target = DB::connection('copy_target');

        $target->table('plates')->where('id', $target->table('plates')->min('id'))->increment('price', 0.01);
        $result = $copier->verify(['plates']);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('plates', implode("\n", $result['report']));

        $target->table('plates')->where('id', $target->table('plates')->min('id'))->decrement('price', 0.01);
        $this->assertTrue($copier->verify(['plates'])['ok']);

        $id = $target->table('types')->min('id');
        $target->table('types')->where('id', $id)->update(['name' => $target->table('types')->where('id', $id)->value('name').'x']);
        $this->assertFalse($copier->verify(['types'])['ok']);
    }

    public function testANonEmptyTargetIsRefusedUnlessTruncated(): void
    {
        $log = [];
        $copier = $this->copier($log);
        $copier->copy($copier->tables());

        $this->assertNotSame([], $copier->preflight($copier->tables(), false));

        $again = $copier->copyAndVerify($copier->tables(), true);
        $this->assertTrue($again['ok'], implode("\n", $again['report']));
    }

    public function testTheSameDatabaseIsRefused(): void
    {
        $log = [];
        $copier = new Copier(config('database.default'), config('database.default'), function () {});
        $this->assertNotSame([], $copier->preflight($copier->tables(), false));
    }
}
