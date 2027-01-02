<?php

namespace App\Agent\Sql;

use App\Agent\Trace\SqlTrace;
use App\AgentQueryLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Runs ONE read-only statement written by the model for an actor (.claude/plans/PIANO_ASSISTENTE_AI.md, E).
 *
 *  1. analysis: the server turns the statement into a temporary view (it only analyses it, nothing runs) and SqlGuard checks the
 *     objects it depends on; a statement with several commands, a write, SELECT INTO or a data-modifying CTE does not even become a view
 *  2. execution: READ ONLY transaction, the signed identity as a LOCAL setting, timeouts, a cost ceiling from EXPLAIN, a cursor
 *     (DECLARE CURSOR accepts nothing but a SELECT), a bounded FETCH, then ROLLBACK (never COMMIT) and DISCARD ALL
 * A PlanGuard, when given (the tool of the model gives one), also refuses a restaurateur's statements that would time out
 * or give a wrong figure: help for the model, not a security layer.
 * It uses only the connection `pgsql_agent` (role foodsy_agent: no privilege on the tables, no membership, owns nothing).
 */
final class SqlExecutor
{
    // What a statement uses, read from the parse tree the server stored for the temporary view (pg_rewrite.ev_action): function, aggregate and
    // window ids, operators, relations (also pg_catalog tables), types, SQL value functions (current_user...). The first idea was pg_depend,
    // but it does not record "pinned" objects: every built-in function and catalog table is invisible there (found by AgentGuardTest).
    private const FUNCTION_KEYS = ['funcid', 'aggfnoid', 'winfnoid'];

    private const TYPE_KEYS = ['consttype', 'resulttype', 'vartype', 'aggtype', 'funcresulttype', 'wintype', 'array_typeid', 'element_typeid', 'typeid'];

    private const RESOLVE_SQL = <<<'SQL'
SELECT 'pg_proc' AS cls, p.oid::bigint AS oid, n.nspname || '.' || p.proname AS name, p.provolatile::text AS volatile FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE p.oid = ANY (?::oid[])
UNION ALL SELECT 'pg_proc_vol', p.oid::bigint, n.nspname || '.' || p.proname, p.provolatile::text FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE p.oid = ANY (?::oid[])
UNION ALL SELECT 'pg_operator', o.oid::bigint, n.nspname || '.' || o.oprname, NULL FROM pg_operator o JOIN pg_namespace n ON n.oid = o.oprnamespace WHERE o.oid = ANY (?::oid[])
UNION ALL SELECT 'pg_class', c.oid::bigint, n.nspname || '.' || c.relname, NULL FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE c.oid = ANY (?::oid[])
UNION ALL SELECT 'pg_type', t.oid::bigint, n.nspname || '.' || t.typname, NULL FROM pg_type t JOIN pg_namespace n ON n.oid = t.typnamespace WHERE t.oid = ANY (?::oid[])
SQL;

    public function __construct(
        private ?ContextSigner $signer = null,
        private ?SqlGuard $guard = null,
        private string $connection = 'pgsql_agent',
        private ?PlanGuard $planGuard = null,
        private ?ResultCache $cache = null,
    ) {
        $this->signer ??= new ContextSigner;
        $this->guard ??= new SqlGuard;
    }

    /** $fresh = skip the cache, both ways (it exists only when the constructor received one) */
    public function run(string $sql, Actor $actor, ?string $conversationId = null, ?int $maxBytes = null, bool $fresh = false): QueryResult
    {
        $cached = null;
        $started = microtime(true);
        $requestId = (string) Str::uuid();
        try {
            $sql = $this->clean($sql);
            $key = $fresh ? null : $this->cache?->key($sql, $actor, $maxBytes, $this->connection);
            $result = $key !== null ? $this->cache->get($key) : null;
            $hit = $result !== null;
            $cached = $key === null ? null : ($hit ? ResultCache::HIT : ResultCache::MISS);
            if ($result === null) {
                $result = $this->execute($sql, $actor, $maxBytes);
                // a refusal or a timeout throws before this line: only good results are kept
                if ($key !== null) {
                    $this->cache->put($key, $result);
                }
            }
            $this->log($requestId, $actor, $conversationId, $sql, 'ok', $result->limit, count($result->rows), $result->ms, $result->planCost, null, $cached);
            SqlTrace::executed($sql, count($result->rows), $result->ms, null, $hit);

            return $result;
        } catch (\Throwable $e) {
            // anything else (the database is down, the key is missing) is a refusal too: details to the server log, never to the model or the person
            if (! $e instanceof SqlRejected) {
                report($e);
                $e = new SqlRejected('unavailable', 'The data cannot be read at the moment.');
            }
            $ms = (int) ((microtime(true) - $started) * 1000);
            // the trace is shown to the person: the category, never the text of the database
            SqlTrace::executed($sql, null, $ms, $e->category());
            $this->log($requestId, $actor, $conversationId, $sql, $e->category() === 'timeout' ? 'timeout' : 'rejected', $e->category(), 0, $ms, null, $e->reason, $cached);
            throw $e;
        }
    }

    /** the statement without its closing semicolon */
    private function clean(string $sql): string
    {
        $sql = trim($sql);
        $sql = rtrim($sql, "; \t\r\n");
        if ($sql === '') {
            throw new SqlRejected('empty', 'The statement is empty.');
        }
        if (strlen($sql) > (int) config('agent.sql.max_length')) {
            throw new SqlRejected('too_long', 'The statement is too long: simplify it.');
        }
        if (str_contains($sql, "\0") || ! mb_check_encoding($sql, 'UTF-8')) {
            throw new SqlRejected('encoding', 'The statement contains invalid characters.');
        }

        return $sql;
    }

    private function execute(string $sql, Actor $actor, ?int $maxBytes = null): QueryResult
    {
        $pdo = DB::connection($this->connection)->getPdo();
        $this->analyse($pdo, $sql, $actor);

        $level = $actor->level;
        $maxRows = (int) config("agent.sql.max_rows.{$level}", 200);
        $timeout = (int) config("agent.sql.timeout_ms.{$level}", 5000);
        $started = microtime(true);
        $opened = false;
        try {
            $pdo->exec('BEGIN READ ONLY');
            $opened = true;
            $pdo->exec('SET LOCAL statement_timeout = '.$timeout);
            $pdo->exec("SET LOCAL lock_timeout = '1s'");
            $set = $pdo->prepare('SELECT set_config(?, ?, true)');
            $set->execute(['foodsy.ctx', $this->signer->token($actor->userId)]);

            $plan = $this->plan($pdo, $sql);
            $cost = (float) ($plan['Total Cost'] ?? 0);
            if ($cost > (float) config('agent.sql.max_plan_cost')) {
                throw new SqlRejected('too_expensive', 'The statement would read too much data. Filter by restaurant or period, or aggregate.');
            }
            if ($level === Actor::PARTNER && $this->planGuard !== null) {
                $this->guardPartner($pdo, $plan);
            }

            $pdo->prepare('DECLARE agent_cursor NO SCROLL CURSOR FOR '.$sql)->execute();
            $stmt = $pdo->query('FETCH FORWARD '.($maxRows + 1).' FROM agent_cursor');
            $columns = [];
            for ($i = 0; $i < $stmt->columnCount(); $i++) {
                $meta = $stmt->getColumnMeta($i);
                $columns[] = ['name' => $meta['name'], 'type' => $meta['native_type'] ?? 'unknown'];
            }
            $rows = $stmt->fetchAll(\PDO::FETCH_NUM);
        } catch (\PDOException $e) {
            throw $this->sanitize($e, $actor);
        } finally {
            if ($opened) {
                try {
                    $pdo->exec('ROLLBACK');
                } catch (\Throwable) {
                }
            }
            try {
                $pdo->exec('DISCARD ALL');
            } catch (\Throwable) {
            }
        }

        $truncated = count($rows) > $maxRows;
        $rows = array_slice($rows, 0, $maxRows);
        [$rows, $bytesCut] = $this->fitBytes($rows, $maxBytes);

        return new QueryResult($columns, $rows, $truncated || $bytesCut, (int) ((microtime(true) - $started) * 1000), $cost,
            $bytesCut ? SqlRejected::SIZE_LIMIT : ($truncated ? SqlRejected::ROW_LIMIT : null));
    }

    /** the statement becomes a temporary view only to be analysed; the transaction is always rolled back */
    private function analyse(\PDO $pdo, string $sql, Actor $actor): void
    {
        $name = 'agent_probe_'.bin2hex(random_bytes(6));
        $opened = false;
        try {
            // READ WRITE on purpose: the role is read-only by default and CREATE VIEW is a write; the SQL itself can only be a SELECT here
            $pdo->exec('BEGIN READ WRITE');
            $opened = true;
            $pdo->prepare("CREATE TEMP VIEW {$name} AS {$sql}")->execute();
            $q = $pdo->prepare("SELECT r.ev_action::text AS tree, c.oid AS self FROM pg_rewrite r JOIN pg_class c ON c.oid = r.ev_class WHERE c.oid = to_regclass(?)");
            $q->execute(["pg_temp.{$name}"]);
            $row = $q->fetch(\PDO::FETCH_OBJ);
            if (! $row) {
                throw new SqlRejected('analysis', 'The statement could not be analysed.');
            }
            $deps = $this->dependencies($pdo, (string) $row->tree, (int) $row->self);
        } catch (\PDOException $e) {
            throw $this->sanitize($e, $actor);
        } finally {
            if ($opened) {
                try {
                    $pdo->exec('ROLLBACK');
                } catch (\Throwable) {
                }
            }
        }
        $this->guard->check($deps, $actor);
    }

    /** @return list<object> everything the parse tree refers to, with its real (schema-qualified) name */
    private function dependencies(\PDO $pdo, string $tree, int $self): array
    {
        $ids = ['func' => [], 'opfunc' => [], 'op' => [], 'rel' => [], 'type' => []];
        preg_match_all('/:(\w+) (\d+)\b/', $tree, $m, PREG_SET_ORDER);
        foreach ($m as [, $key, $oid]) {
            $oid = (int) $oid;
            if ($oid === 0) {
                continue;
            }
            if (in_array($key, self::FUNCTION_KEYS, true)) {
                $ids['func'][$oid] = true;
            } elseif ($key === 'opfuncid') {
                $ids['opfunc'][$oid] = true;
            } elseif ($key === 'opno') {
                $ids['op'][$oid] = true;
            } elseif ($key === 'relid') {
                $ids['rel'][$oid] = true;
            } elseif (in_array($key, self::TYPE_KEYS, true)) {
                $ids['type'][$oid] = true;
            }
        }
        $deps = [];
        $list = fn (array $set) => '{'.implode(',', array_keys($set)).'}';
        $q = $pdo->prepare(self::RESOLVE_SQL);
        $q->execute([$list($ids['func']), $list($ids['opfunc']), $list($ids['op']), $list($ids['rel']), $list($ids['type'])]);
        $seen = ['pg_proc' => [], 'pg_proc_vol' => [], 'pg_operator' => [], 'pg_class' => [], 'pg_type' => []];
        foreach ($q->fetchAll(\PDO::FETCH_OBJ) as $r) {
            $seen[$r->cls][(int) $r->oid] = true;
            $deps[] = (object) ['cls' => $r->cls, 'oid' => (int) $r->oid, 'name' => $r->name, 'volatile' => $r->volatile, 'self' => $r->cls === 'pg_class' && (int) $r->oid === $self];
        }
        // the first query lists ALL functions: keep only the ones named by FUNCTION_KEYS as "pg_proc", the rest only for volatility
        $deps = array_values(array_filter($deps, fn ($d) => match ($d->cls) {
            'pg_proc' => isset($ids['func'][$d->oid]),
            'pg_proc_vol' => isset($ids['opfunc'][$d->oid]),
            'pg_operator' => isset($ids['op'][$d->oid]),
            'pg_class' => isset($ids['rel'][$d->oid]),
            default => isset($ids['type'][$d->oid]),
        }));
        // an id that resolved to nothing (a dropped object, a corrupted tree) is refused rather than ignored
        foreach (['func' => 'pg_proc', 'opfunc' => 'pg_proc_vol', 'op' => 'pg_operator', 'rel' => 'pg_class', 'type' => 'pg_type'] as $kind => $cls) {
            foreach (array_keys($ids[$kind]) as $oid) {
                if (! isset($seen[$cls][$oid])) {
                    throw new SqlRejected('object', 'The statement uses an object that is not available.');
                }
            }
        }
        // SQLValueFunction: CURRENT_DATE .. LOCALTIMESTAMP(n) (0-8) are fine, CURRENT_USER, SESSION_USER, CURRENT_CATALOG... are not
        if (preg_match_all('/\{SQLVALUEFUNCTION :op (\d+)/', $tree, $svf)) {
            foreach ($svf[1] as $op) {
                $deps[] = (object) ['cls' => 'svf', 'oid' => (int) $op, 'name' => (string) $op, 'volatile' => null, 'self' => false];
            }
        }

        return $deps;
    }

    /** @return array<string, mixed> the root node of the plan, views expanded and expressions written out */
    private function plan(\PDO $pdo, string $sql): array
    {
        $q = $pdo->prepare('EXPLAIN (VERBOSE, FORMAT JSON) '.$sql);
        $q->execute();
        $plan = json_decode((string) $q->fetchColumn(), true);

        return (array) ($plan[0]['Plan'] ?? []);
    }

    /** the extra checks of a restaurateur's statement (PlanGuard); its counts run in the same transaction, under the same identity */
    private function guardPartner(\PDO $pdo, array $plan): void
    {
        $mine = null;
        $owned = function () use ($pdo, &$mine): array {
            return $mine ??= array_map('intval', $pdo->query('SELECT id FROM agent.biz_restaurants')->fetchAll(\PDO::FETCH_COLUMN));
        };
        $counts = [];
        $count = function (?array $restaurants, ?string $since, string $table) use ($pdo, &$counts): int {
            $view = $table === 'promotion_redemptions' ? 'agent.biz_redemptions' : 'agent.biz_orders';
            $where = ['true'];
            $values = [];
            if ($restaurants !== null) {
                $where[] = 'restaurant_id = ANY (?::bigint[])';
                $values[] = '{'.implode(',', array_map('intval', $restaurants)).'}';
            }
            if ($since !== null) {
                // one day of margin: the local day starts before the UTC one
                $where[] = 'created_at >= ?::date - 1';
                $values[] = $since;
            }
            $key = $view.json_encode($values);
            if (! isset($counts[$key])) {
                $q = $pdo->prepare("SELECT count(*) FROM {$view} WHERE ".implode(' AND ', $where));
                $q->execute($values);
                $counts[$key] = (int) $q->fetchColumn();
            }

            return $counts[$key];
        };
        $this->planGuard->check($plan, $owned, $count, [
            'max_customer_ref_rows' => (int) config('agent.sql.partner_guard.max_customer_ref_rows'),
            'max_correlated_orders' => (int) config('agent.sql.partner_guard.max_correlated_orders'),
        ]);
    }

    /** @return array{0: list<list<mixed>>, 1: bool} */
    private function fitBytes(array $rows, ?int $maxBytes = null): array
    {
        $budget = $maxBytes ?? (int) config('agent.sql.max_result_bytes');
        $used = 0;
        $kept = [];
        foreach ($rows as $row) {
            $used += strlen((string) json_encode($row, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
            if ($used > $budget && $kept) {
                return [$kept, true];
            }
            $kept[] = $row;
        }

        return [$kept, false];
    }

    /** a database error as a message the model can use, without internals */
    private function sanitize(\PDOException $e, ?Actor $actor = null): SqlRejected
    {
        $state = (string) ($e->errorInfo[0] ?? $e->getCode());
        $message = (string) ($e->errorInfo[2] ?? $e->getMessage());
        $line = trim(strtok($message, "\n") ?: '');
        // the extended protocol refuses several commands: that is the multiple-statement case
        if (str_contains($line, 'multiple commands')) {
            return new SqlRejected('multiple', 'Only one statement is allowed.');
        }

        return match (true) {
            $state === '57014' => new SqlRejected('timeout', 'The statement took too long. Filter, aggregate or reduce the period.'
                .($actor?->level === Actor::PARTNER ? " Do not retry it as it is: keep one restaurant_id, add local_date >= DATE 'YYYY-MM-DD' for the last 90 days at most, GROUP BY restaurant_id and period, avoid customer_ref and self-joins. Revenue, offers, time slots, dishes, customers and promotions are already in revenue_opportunities." : '')),
            $state === '42P01' && $actor !== null => new SqlRejected('unknown_relation', 'SQL error: '.Str::limit($line, 200, '').'.'.ViewHints::forMissing($this->missingRelation($line), $actor)),
            $state === '42501' => new SqlRejected('permission', 'Not available: only the documented views can be queried. Use their bare names (no public. prefix, no base tables).'.($actor !== null ? ' Views: '.implode(', ', ViewHints::available($actor)).'.' : '')),
            $state === '25006' => new SqlRejected('read_only', 'Only reading is allowed.'),
            // syntax and semantic errors (class 42) and data errors (class 22): the message helps the model to fix the statement
            // the two mistakes the model makes most: the message says how to fix them, so the next statement is right
            $state === '42702' => new SqlRejected('sql_error', 'SQL error: '.Str::limit($line, 200, '').'. Joined views share column names: prefix EVERY column with its table alias (o.restaurant_id, i.plate_id), also in GROUP BY and ORDER BY.'),
            $state === '42701' => new SqlRejected('sql_error', 'SQL error: '.Str::limit($line, 200, '').'. Give every computed column its own alias (count(*) AS orders, count(DISTINCT x.id) AS uses).'),
            $state === '42703' => new SqlRejected('sql_error', 'SQL error: '.Str::limit($line, 200, '').'. Use only the columns listed for that view in the schema above.'),
            str_starts_with($state, '42') || str_starts_with($state, '22') || $state === '0A000' => new SqlRejected('sql_error', 'SQL error: '.Str::limit($line, 300, '')),
            default => new SqlRejected('error', 'The statement could not be run.'),
        };
    }

    private function missingRelation(string $line): string
    {
        return preg_match('/relation "([^"]+)" does not exist/', $line, $m) ? $m[1] : '';
    }

    /** the audit row (reject_reason = the category); a refused, cut or cacheable statement also leaves a line in the server log (precise cause, cache_hit or cache_miss), never the SQL */
    private function log(string $requestId, Actor $actor, ?string $conversationId, string $sql, string $outcome, ?string $category, int $rows, int $ms, ?float $cost, ?string $detail = null, ?string $cached = null): void
    {
        if ($category !== null || $cached !== null) {
            Log::info('agent.sql', ['category' => $category, 'reason' => $detail ?? $category, 'cache' => $cached, 'outcome' => $outcome, 'level' => $actor->level, 'ms' => $ms, 'request_id' => $requestId]);
        }
        try {
            AgentQueryLog::create([
                'request_id' => $requestId, 'user_id' => $actor->userId, 'level' => $actor->level, 'conversation_id' => $conversationId,
                'sql' => Str::limit($sql, 6000, ''), 'ast_hash' => substr(hash('sha256', preg_replace('/\s+/', ' ', $sql) ?? $sql), 0, 16),
                'outcome' => $outcome, 'reject_reason' => $category, 'rows' => $rows, 'ms' => $ms, 'plan_cost' => $cost,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
