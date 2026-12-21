<?php

namespace App\Database;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Copies every table of one Foodsy database to another with the same schema (both built by the migrations), MySQL to
 * PostgreSQL for the migration and the other way round for the rollback (.claude/plans/PIANO_POSTGRES.md), and checks
 * the result row by row. The source is only read, inside one read-only snapshot transaction; the target is written
 * inside one transaction, so a failed copy leaves it as it was.
 *
 *   copy():   source schema must be fully migrated (every source migration is known to the target), target tables empty
 *             (or truncated with $truncate), tables in foreign key order, columns by name, values converted to the
 *             target type (booleans, JSON), sequences set at the end.
 *   verify(): same row counts, and per table the same digest of the canonical rows (nulls, booleans, decimals without
 *             trailing zeros, JSON with sorted keys, timestamps to the second) in primary key order, with the sums of
 *             every decimal column. On a difference it names the table, the chunk and the first different row.
 */
final class Copier
{
    /** never copied: each database keeps its own list of applied migrations */
    private const SKIP = ['migrations'];

    /**
     * The admin's fee configuration (.claude/plans/PIANO_FEE_PIATTAFORMA.md) is not demo data: a target that already
     * holds some is never overwritten unless the caller asks for it (overwriteFees), not even with truncate.
     */
    public const FEE_TABLES = ['platform_fee_tiers', 'platform_fee_settings'];

    private bool $overwriteFees = false;

    /** allow the copy to replace fee tables that already hold rows in the target */
    public function overwriteFees(bool $yes = true): static
    {
        $this->overwriteFees = $yes;

        return $this;
    }

    private const DIGEST_CHUNK = 5000;

    private Connection $from;

    private Connection $to;

    /** true while copyAndVerify() keeps ONE snapshot of the source for the copy and the comparison */
    private bool $held = false;

    /** @var array<string, array> */
    private array $meta = [];

    /** @param callable(string):void $log */
    public function __construct(private readonly string $fromName, private readonly string $toName, private $log, private readonly int $chunk = 5000)
    {
        $this->from = DB::connection($fromName);
        $this->to = DB::connection($toName);
    }

    /** the tables of the target in foreign key order (parents first), without the skipped ones */
    public function tables(?array $only = null): array
    {
        $names = array_values(array_diff(Schema::connection($this->toName)->getTableListing(schemaQualified: false), self::SKIP));
        $parents = [];
        foreach ($names as $t) {
            $parents[$t] = [];
            foreach (Schema::connection($this->toName)->getForeignKeys($t) as $fk) {
                if ($fk['foreign_table'] !== $t && in_array($fk['foreign_table'], $names, true)) {
                    $parents[$t][] = $fk['foreign_table'];
                }
            }
        }
        $ordered = [];
        while ($parents) {
            $ready = array_keys(array_filter($parents, fn ($p) => array_diff($p, $ordered) === []));
            if ($ready === []) {
                throw new RuntimeException('Circular foreign keys between: '.implode(', ', array_keys($parents)));
            }
            sort($ready);
            foreach ($ready as $t) {
                $ordered[] = $t;
                unset($parents[$t]);
            }
        }

        return $only ? array_values(array_intersect($ordered, $only)) : $ordered;
    }

    /** problems that forbid the copy, [] when it can start */
    public function preflight(array $tables, bool $truncate): array
    {
        $problems = [];
        if ($this->same()) {
            $problems[] = 'source and target are the same database';
        }
        $known = $this->to->table('migrations')->pluck('migration')->all();
        $missing = Schema::connection($this->fromName)->hasTable('migrations')
            ? array_diff($this->from->table('migrations')->pluck('migration')->all(), $known)
            : [];
        if ($missing) {
            $problems[] = 'the source has migrations the target does not know: '.implode(', ', $missing);
        }
        foreach ($tables as $t) {
            $targetCols = array_column($this->columns($this->to, $t), 'name');
            $extra = array_diff(array_column($this->columns($this->from, $t), 'name'), $targetCols);
            if ($extra) {
                $problems[] = "{$t}: source columns missing in the target: ".implode(', ', $extra);
            }
            $isFee = in_array($t, self::FEE_TABLES, true);
            if ($isFee && ! $this->overwriteFees && $this->to->table($t)->exists()) {
                $problems[] = "{$t}: the target holds the admin's fee configuration and the copy would overwrite it (pass --overwrite-fees to replace it)";
            } elseif (! $truncate && ! ($isFee && $this->overwriteFees) && $this->to->table($t)->exists()) {
                $problems[] = "{$t}: the target is not empty";
            }
        }

        return $problems;
    }

    /** @return array<string, int> rows copied per table */
    public function copy(array $tables, bool $truncate = false): array
    {
        $out = [];
        $this->snapshot();
        try {
            // PostgreSQL: the whole copy is ONE transaction (TRUNCATE included): an error leaves the old rows untouched.
            // MySQL target (the way back): TRUNCATE is DDL (implicit commit) and one transaction of 870k rows needs more
            // memory than the 1 GiB container has (the server was killed in the rehearsal), so it commits per chunk; the
            // target is empty after the TRUNCATE and a failed run is simply repeated with --truncate-target.
            $atomic = $this->to->getDriverName() === 'pgsql';
            $run = function () use ($tables, $truncate, &$out) {
                if ($truncate) {
                    $this->truncate($tables);
                } elseif ($this->overwriteFees && ($fees = array_values(array_intersect($tables, self::FEE_TABLES)))) {
                    $this->truncate($fees);
                }
                foreach ($tables as $t) {
                    $out[$t] = $this->copyTable($t);
                    ($this->log)(sprintf('  %-24s %9d rows', $t, $out[$t]));
                }
            };
            $atomic ? $this->to->transaction($run) : $run();
        } finally {
            $this->release();
        }
        $sequences = Sequences::sync($this->toName);
        ($this->log)("  sequences set: {$sequences}");

        return $out;
    }

    /**
     * The copy and the comparison against the SAME snapshot of the source: what is compared is exactly what was copied,
     * even if the source keeps receiving writes (the rehearsal on the live database).
     *
     * @return array{rows: array<string, int>, ok: bool, report: list<string>}
     */
    public function copyAndVerify(array $tables, bool $truncate = false): array
    {
        $this->snapshot();
        $this->held = true;
        try {
            $rows = $this->copy($tables, $truncate);
            $result = $this->verify($tables);
        } finally {
            $this->held = false;
            $this->release();
        }

        return ['rows' => $rows] + $result;
    }

    /** @return array{ok: bool, report: list<string>} */
    public function verify(array $tables): array
    {
        $report = [];
        $ok = true;
        $this->snapshot();
        try {
            foreach ($tables as $t) {
                $a = $this->digest($this->from, $t);
                $b = $this->digest($this->to, $t);
                $same = $a['count'] === $b['count'] && $a['chunks'] === $b['chunks'] && $a['sums'] === $b['sums'];
                $ok = $ok && $same;
                $sums = $a['sums'] ? ' sums '.implode(' ', array_map(fn ($c, $s) => "{$c}={$s}", array_keys($a['sums']), $a['sums'])) : '';
                $report[] = sprintf('%s %-24s %9d / %-9d rows%s', $same ? 'ok  ' : 'FAIL', $t, $a['count'], $b['count'], $same ? $sums : '');
                if (! $same) {
                    $report[] = '     '.$this->firstDifference($t, $a, $b);
                }
            }
        } finally {
            $this->release();
        }
        foreach ($this->sequenceProblems() as $p) {
            $ok = false;
            $report[] = "FAIL {$p}";
        }

        return ['ok' => $ok, 'report' => $report];
    }

    // ---------------------------------------------------------------------------------------------------------------

    private function same(): bool
    {
        $a = $this->from->getConfig();
        $b = $this->to->getConfig();

        return ($a['driver'] ?? null) === ($b['driver'] ?? null) && ($a['host'] ?? null) === ($b['host'] ?? null)
            && (string) ($a['port'] ?? '') === (string) ($b['port'] ?? '') && ($a['database'] ?? null) === ($b['database'] ?? null);
    }

    /** the source is read inside one read-only transaction: one consistent picture of all the tables */
    private function snapshot(): void
    {
        if ($this->held) {
            return;
        }
        $driver = $this->from->getDriverName();
        if ($driver === 'pgsql') {
            $this->from->statement('SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        } elseif ($driver !== 'sqlite') {
            $this->from->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $this->from->statement('SET SESSION TRANSACTION READ ONLY');
        }
        $this->from->beginTransaction();
        // the snapshot starts at the first consistent read of an InnoDB table (MySQL) or of any statement (PostgreSQL)
        $this->from->select($driver === 'sqlite' ? 'select 1' : 'select count(*) from migrations');
    }

    private function release(): void
    {
        if ($this->held) {
            return;
        }
        if ($this->from->transactionLevel() > 0) {
            $this->from->rollBack();
        }
    }

    private function truncate(array $tables): void
    {
        if ($this->to->getDriverName() === 'pgsql') {
            $grammar = $this->to->getQueryGrammar();
            $this->to->statement('TRUNCATE '.implode(', ', array_map(fn ($t) => $grammar->wrap($t), $tables)).' RESTART IDENTITY CASCADE');

            return;
        }
        if ($this->to->getDriverName() === 'sqlite') {
            // children first (the list is in parent-first order)
            foreach (array_reverse($tables) as $t) {
                $this->to->table($t)->delete();
            }

            return;
        }
        $this->to->statement('SET FOREIGN_KEY_CHECKS=0');
        foreach ($tables as $t) {
            $this->to->statement('TRUNCATE TABLE '.$this->to->getQueryGrammar()->wrap($t));
        }
        $this->to->statement('SET FOREIGN_KEY_CHECKS=1');
    }

    private function columns(Connection $db, string $table): array
    {
        $name = $db === $this->from ? $this->fromName : $this->toName;

        return $this->meta[$name][$table] ??= Schema::connection($name)->getColumns($table);
    }

    /** the columns that exist on both sides, in target order, with the kind of value each one holds */
    private function common(string $table): array
    {
        $source = array_column($this->columns($this->from, $table), 'name');
        $cols = [];
        foreach ($this->columns($this->to, $table) as $c) {
            if (in_array($c['name'], $source, true)) {
                $cols[$c['name']] = self::kind($c);
            }
        }

        return $cols;
    }

    private static function kind(array $column): string
    {
        $name = strtolower($column['type_name'] ?? '');
        $type = strtolower($column['type'] ?? '');

        return match (true) {
            $name === 'bool' || $type === 'tinyint(1)' || $type === 'boolean' => 'bool',
            str_contains($name, 'json') => 'json',
            in_array($name, ['numeric', 'decimal', 'float', 'double', 'real', 'float4', 'float8'], true) => 'number',
            str_contains($name, 'timestamp') || $name === 'datetime' => 'timestamp',
            default => 'text',
        };
    }

    /** the columns that order the rows the same way on both sides: the primary key, or every column */
    private function orderBy(string $table, array $cols): array
    {
        foreach (Schema::connection($this->toName)->getIndexes($table) as $index) {
            if ($index['primary'] ?? false) {
                return $index['columns'];
            }
        }

        return array_keys($cols);
    }

    /**
     * Strings sort by the collation of each engine (MySQL utf8mb4_unicode_ci ignores case and punctuation weights, PostgreSQL
     * does not): to put the rows of both sides in the same order, text keys are ordered by their bytes.
     */
    private function orderByColumn($query, Connection $db, string $table, string $column): void
    {
        $meta = collect($this->columns($db, $table))->firstWhere('name', $column);
        $type = strtolower($meta['type_name'] ?? '');
        $isText = in_array($type, ['varchar', 'char', 'text', 'tinytext', 'mediumtext', 'longtext', 'citext', 'bpchar', 'string'], true);
        if (! $isText) {
            $query->orderBy($column);

            return;
        }
        $wrapped = $db->getQueryGrammar()->wrap($column);
        match ($db->getDriverName()) {
            'mysql', 'mariadb' => $query->orderByRaw("BINARY {$wrapped}"),
            'pgsql' => $query->orderByRaw("{$wrapped} COLLATE \"C\""),
            default => $query->orderBy($column),
        };
    }

    /** @return \Generator<list<object>> chunks of rows in a stable order (keyset on a single id, offset otherwise) */
    private function chunks(Connection $db, string $table, array $cols, int $size): \Generator
    {
        $order = $this->orderBy($table, $cols);
        $select = array_keys($cols);
        $keyset = count($order) === 1 && $order[0] === 'id';
        $last = null;
        $offset = 0;
        while (true) {
            $q = $db->table($table)->select($select);
            if ($keyset) {
                $q->orderBy('id')->limit($size);
                if ($last !== null) {
                    $q->where('id', '>', $last);
                }
            } else {
                foreach ($order as $o) {
                    $this->orderByColumn($q, $db, $table, $o);
                }
                $q->limit($size)->offset($offset);
            }
            $rows = $q->get()->all();
            if ($rows === []) {
                return;
            }
            yield $rows;
            if (count($rows) < $size) {
                return;
            }
            $last = $keyset ? end($rows)->id : null;
            $offset += $size;
        }
    }

    private function copyTable(string $table): int
    {
        $cols = $this->common($table);
        $isPg = $this->to->getDriverName() === 'pgsql';
        $size = min($this->chunk, max(1, intdiv(60000, max(1, count($cols)))));
        $count = 0;
        foreach ($this->chunks($this->from, $table, $cols, $size) as $rows) {
            $batch = [];
            foreach ($rows as $row) {
                $new = [];
                foreach ($cols as $name => $kind) {
                    $v = $row->{$name};
                    if ($v !== null) {
                        $v = match ($kind) {
                            'bool' => (bool) (int) $v,
                            'json' => is_string($v) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                            default => $v,
                        };
                        if ($isPg && is_string($v) && str_contains($v, "\0")) {
                            throw new RuntimeException("{$table}.{$name}: a NUL byte that PostgreSQL cannot store");
                        }
                    }
                    $new[$name] = $v;
                }
                $batch[] = $new;
            }
            $this->to->table($table)->insert($batch);
            $count += count($batch);
        }

        return $count;
    }

    /** @return array{count: int, chunks: list<string>, sums: array<string, string>, rows: array} */
    private function digest(\Illuminate\Database\Connection $db, string $table, ?int $only = null): array
    {
        $cols = $this->common($table);
        $sumCols = array_keys(array_filter($this->columnsByKind($table), fn ($k) => $k === 'decimal'));
        $count = 0;
        $chunks = [];
        $sums = array_fill_keys($sumCols, '0');
        $i = 0;
        foreach ($this->chunks($db, $table, $cols, self::DIGEST_CHUNK) as $rows) {
            $h = hash_init('sha256');
            foreach ($rows as $row) {
                $line = [];
                foreach ($cols as $name => $kind) {
                    $line[] = self::canonical($row->{$name}, $kind);
                    if (isset($sums[$name]) && $row->{$name} !== null) {
                        $sums[$name] = bcadd($sums[$name], (string) $row->{$name}, 6);
                    }
                }
                hash_update($h, implode("\x1f", $line)."\x1e");
            }
            $count += count($rows);
            $chunks[] = hash_final($h);
            if ($only === $i) {
                return ['count' => $count, 'chunks' => $chunks, 'sums' => $sums, 'rows' => array_map(fn ($r) => $r, $rows)];
            }
            $i++;
        }
        $sums = array_map(fn ($s) => rtrim(rtrim($s, '0'), '.') ?: '0', $sums);

        return ['count' => $count, 'chunks' => $chunks, 'sums' => $sums, 'rows' => []];
    }

    /** column => 'decimal' for exact decimals (money), else the plain kind */
    private function columnsByKind(string $table): array
    {
        $out = [];
        foreach ($this->columns($this->to, $table) as $c) {
            $name = strtolower($c['type_name'] ?? '');
            $out[$c['name']] = in_array($name, ['numeric', 'decimal'], true) ? 'decimal' : self::kind($c);
        }

        return $out;
    }

    public static function canonical(mixed $v, string $kind): string
    {
        if ($v === null) {
            return "\x00NULL";
        }

        return match ($kind) {
            'bool' => ((bool) (int) $v) ? '1' : '0',
            'number' => is_numeric($v) && str_contains((string) $v, '.') ? (rtrim(rtrim((string) $v, '0'), '.') ?: '0') : (string) $v,
            'timestamp' => substr((string) $v, 0, 19),
            'json' => self::canonicalJson($v),
            default => is_bool($v) ? ($v ? '1' : '0') : (string) $v,
        };
    }

    private static function canonicalJson(mixed $v): string
    {
        $decoded = is_string($v) ? json_decode($v, true) : $v;
        $sort = function ($x) use (&$sort) {
            if (is_array($x)) {
                array_is_list($x) ? null : ksort($x);
                return array_map($sort, $x);
            }

            return $x;
        };

        return json_encode($sort($decoded), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function firstDifference(string $table, array $a, array $b): string
    {
        if ($a['sums'] !== $b['sums']) {
            $col = array_keys(array_filter($a['sums'], fn ($v, $k) => $v !== ($b['sums'][$k] ?? null), ARRAY_FILTER_USE_BOTH))[0] ?? '?';

            return "sum of {$col}: {$a['sums'][$col]} against ".($b['sums'][$col] ?? '?');
        }
        foreach ($a['chunks'] as $i => $digest) {
            if (($b['chunks'][$i] ?? null) === $digest) {
                continue;
            }
            $cols = $this->common($table);
            $ra = $this->digest($this->from, $table, $i)['rows'];
            $rb = $this->digest($this->to, $table, $i)['rows'];
            foreach ($ra as $n => $row) {
                foreach ($cols as $name => $kind) {
                    $x = self::canonical($row->{$name}, $kind);
                    $y = isset($rb[$n]) ? self::canonical($rb[$n]->{$name}, $kind) : '(no row)';
                    if ($x !== $y) {
                        return "chunk {$i}, row ".($i * self::DIGEST_CHUNK + $n + 1).", column {$name}: ".substr($x, 0, 60).' against '.substr($y, 0, 60);
                    }
                }
            }

            return "chunk {$i}: different row counts";
        }

        return 'different row counts';
    }

    /** the id sequences of PostgreSQL must be at least at the highest id of the table */
    private function sequenceProblems(): array
    {
        if ($this->to->getDriverName() !== 'pgsql') {
            return [];
        }
        $problems = [];
        $grammar = $this->to->getQueryGrammar();
        $tables = $this->to->table('information_schema.columns')->whereRaw('table_schema = current_schema()')
            ->where('column_name', 'id')->where('column_default', 'like', 'nextval%')->pluck('table_name');
        foreach ($tables as $t) {
            if (in_array($t, self::SKIP, true)) {
                continue;
            }
            $max = (int) $this->to->table($t)->max('id');
            $seq = $this->to->selectOne("select pg_get_serial_sequence(?, 'id') as s", [$grammar->wrap($t)])->s;
            $last = (int) $this->to->selectOne("select last_value from {$seq}")->last_value;
            if ($last < $max) {
                $problems[] = "sequence of {$t}: {$last} below the highest id {$max}";
            }
        }

        return $problems;
    }
}
