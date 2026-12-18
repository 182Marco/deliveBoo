<?php

namespace Tests\Feature\Demo\Concerns;

use App\Demo\DemoRows;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Helpers of the install/adopt tests: a fingerprint of the demo rows and an emptied database
trait DemoSnapshots
{
    /** demo keys of every marked table plus a few totals: equal fingerprints = equal datasets */
    protected function snapshot(): array
    {
        $out = [];
        foreach (DemoRows::TABLES as $table) {
            $keys = DB::table($table)->whereNotNull('demo_key')->orderBy('demo_key')->pluck('demo_key')->all();
            $out[$table] = ['rows' => DB::table($table)->count(), 'keys' => sha1(implode("\n", $keys)), 'marked' => count($keys)];
        }
        $out['totals'] = [
            'order_value' => round((float) DB::table('orders')->sum('price'), 2),
            'order_lines' => DB::table('order_plate')->count(),
            'stars' => (int) DB::table('reviews')->sum('rating'),
            'last_order' => DB::table('orders')->max('created_at'),
        ];

        return $out;
    }

    /** delete every row of every table but migrations (rolled back with the test transaction) */
    protected function emptyDatabase(): void
    {
        $tables = array_values(array_diff(Schema::getTableListing(schemaQualified: false), ['migrations']));
        for ($pass = 0; $tables && $pass < 10; $pass++) {
            foreach ($tables as $i => $table) {
                try {
                    // a savepoint: PostgreSQL aborts the whole transaction of the test on the first foreign key error
                    DB::transaction(fn () => DB::table($table)->delete());
                    unset($tables[$i]);
                } catch (\Illuminate\Database\QueryException) {
                    // a table still referenced by another one: next pass
                }
            }
        }
        $this->assertSame([], array_values($tables), 'tables that could not be emptied');
    }
}
