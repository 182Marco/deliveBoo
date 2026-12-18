<?php

namespace App\Database;

use Illuminate\Support\Facades\DB;

/**
 * PostgreSQL does not move the sequence of an id column when a row is inserted with an explicit id (MySQL moves
 * AUTO_INCREMENT by itself): the next insert would then collide. sync() sets every id sequence to the highest id in use.
 * Idempotent, a no-op on any other database. Called at the end of the seeders and of the demo install/adopt commands.
 */
final class Sequences
{
    /** @return int number of sequences set */
    public static function sync(): int
    {
        if (! Dialect::isPostgres()) {
            return 0;
        }

        $grammar = DB::connection()->getQueryGrammar();
        $tables = DB::table('information_schema.columns')
            ->whereRaw('table_schema = current_schema()')
            ->where('column_name', 'id')
            ->where('column_default', 'like', 'nextval%')
            ->pluck('table_name');

        foreach ($tables as $table) {
            $wrapped = $grammar->wrap($table);
            DB::statement(
                "select setval(pg_get_serial_sequence(?, 'id'), coalesce(max(id), 1), max(id) is not null) from {$wrapped}",
                [$wrapped],
            );
        }

        return count($tables);
    }
}
