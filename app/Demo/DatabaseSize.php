<?php

namespace App\Demo;

use App\Database\Dialect;
use Illuminate\Support\Facades\DB;

/**
 * Space used by the database (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §9.13), measured by foodsy:demo:maintain
 * and kept in demo_state "size_history" (last HISTORY measures). MySQL: information_schema per table (data, indexes,
 * free pages, estimated rows), PostgreSQL: pg_table_size / pg_indexes_size / pg_stat_user_tables; SQLite (tests): the whole file only. Thresholds demo_data.db_warn_mb / db_max_mb:
 * foodsy:demo:status turns red above the maximum. InnoDB reuses the pages freed by the pruning but never gives
 * them back to the disk: OPTIMIZE TABLE stays a manual operation.
 */
final class DatabaseSize
{
    public const HISTORY = 200;

    public const TABLES = ['orders', 'order_plate', 'reviews', 'users', 'stats_monthly'];

    // a table with more than this share of free pages is worth an OPTIMIZE TABLE by hand
    public const FREE_SHARE_WARNING = 0.3;

    /** @return array{at: string, total_mb: float, tables: array<string, array>} */
    public static function measure(): array
    {
        $mb = fn ($bytes) => round(((float) $bytes) / 1048576, 1);
        $tables = [];

        if (Dialect::isPostgres()) {
            // the size of a table is its heap and TOAST (pg_table_size) apart from its indexes; the "free" part is the
            // share of dead tuples (rows deleted or updated that VACUUM has not reclaimed yet), as an estimate of the bytes
            $rows = DB::select(
                'select c.relname as name, pg_table_size(c.oid) as data, pg_indexes_size(c.oid) as indexes, '
                .'(case when s.n_live_tup + s.n_dead_tup > 0 then pg_table_size(c.oid) * s.n_dead_tup::float8 / (s.n_live_tup + s.n_dead_tup) else 0 end) as free, '
                .'coalesce(s.n_live_tup, 0) as estimated_rows '
                .'from pg_class c join pg_namespace n on n.oid = c.relnamespace left join pg_stat_user_tables s on s.relid = c.oid '
                ."where c.relkind = 'r' and n.nspname = current_schema()"
            );
            $total = 0.0;
            foreach ($rows as $row) {
                $total += (float) $row->data + (float) $row->indexes;
                if (in_array($row->name, self::TABLES, true)) {
                    $tables[$row->name] = ['data_mb' => $mb($row->data), 'index_mb' => $mb($row->indexes), 'free_mb' => $mb($row->free),
                        'rows' => (int) $row->estimated_rows];
                }
            }
            $totalMb = $mb($total);
        } elseif (Dialect::isMysql()) {
            $rows = DB::table('information_schema.tables')->where('table_schema', DB::connection()->getDatabaseName())
                ->get(['table_name AS name', 'data_length AS data', 'index_length AS indexes', 'data_free AS free', 'table_rows AS estimated_rows']);
            $total = 0.0;
            foreach ($rows as $row) {
                $total += (float) $row->data + (float) $row->indexes;
                if (in_array($row->name, self::TABLES, true)) {
                    $tables[$row->name] = ['data_mb' => $mb($row->data), 'index_mb' => $mb($row->indexes), 'free_mb' => $mb($row->free),
                        'rows' => (int) $row->estimated_rows];
                }
            }
            $totalMb = $mb($total);
        } else {
            $pages = (int) (DB::selectOne('PRAGMA page_count')->page_count ?? 0);
            $size = (int) (DB::selectOne('PRAGMA page_size')->page_size ?? 0);
            $totalMb = $mb($pages * $size);
            foreach (self::TABLES as $table) {
                $tables[$table] = ['rows' => DB::table($table)->count()];
            }
        }
        ksort($tables);

        return ['at' => now()->utc()->toIso8601String(), 'total_mb' => $totalMb, 'tables' => $tables];
    }

    public static function record(array $measure): void
    {
        $history = DemoState::get('size_history', []);
        $history[] = $measure;
        DemoState::put('size_history', array_slice($history, -self::HISTORY));
    }

    public static function last(): ?array
    {
        $history = DemoState::get('size_history', []);

        return $history ? end($history) : null;
    }

    /** [errors, warnings] of a measure against the thresholds */
    public static function problems(?array $measure): array
    {
        if ($measure === null) {
            return [[], []];
        }
        $errors = [];
        $warnings = [];
        $max = config('demo_data.db_max_mb');
        $warn = config('demo_data.db_warn_mb');
        if ($max !== null && $max !== '' && $measure['total_mb'] > (float) $max) {
            $errors[] = "database {$measure['total_mb']} MB above the maximum of {$max} MB";
        } elseif ($warn !== null && $warn !== '' && $measure['total_mb'] > (float) $warn) {
            $warnings[] = "database {$measure['total_mb']} MB above the warning of {$warn} MB";
        }
        foreach ($measure['tables'] as $name => $t) {
            $used = ($t['data_mb'] ?? 0) + ($t['index_mb'] ?? 0);
            if (isset($t['free_mb']) && $used > 0 && $t['free_mb'] / ($used + $t['free_mb']) > self::FREE_SHARE_WARNING) {
                $warnings[] = "{$name}: {$t['free_mb']} MB of free pages (".(Dialect::isPostgres() ? 'VACUUM FULL' : 'OPTIMIZE TABLE').' by hand)';
            }
        }

        return [$errors, $warnings];
    }

    /** ANALYZE after the pruning: fresh statistics for the query planner (MySQL and PostgreSQL, cheap) */
    public static function analyze(): void
    {
        if (Dialect::isPostgres()) {
            $grammar = DB::connection()->getQueryGrammar();
            DB::statement('ANALYZE '.implode(', ', array_map(fn ($t) => $grammar->wrap($t), self::TABLES)));
        } elseif (Dialect::isMysql()) {
            // select, not statement: ANALYZE returns a result set that must be read
            DB::select('ANALYZE TABLE '.implode(', ', array_map(fn ($t) => "`{$t}`", self::TABLES)));
        }
    }
}
