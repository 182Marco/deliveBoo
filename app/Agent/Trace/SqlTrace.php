<?php

namespace App\Agent\Trace;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * The list of the SQL statements ACTUALLY executed while the assistant answers, in the order they ran (.claude/plans/PIANO_ASSISTENTE_AI.md,
 * «Trasparenza SQL»). Two central points feed it, so nothing depends on what the model says it did:
 *  - SqlExecutor (the connection of the agent: statements written by the model, also through scan_reviews): one entry per statement, run or refused;
 *  - the Laravel connections (queries of the server-side tools such as simulate_fees, partner_concentration, propose_order): a listener on every
 *    SELECT while a tool is running; rows come from Connection::select/cursor (TracedConnection).
 * Nothing is invented: a tool that runs no SQL leaves no entry, a statement answered from the memory of the run is not an execution.
 * Values are never shown unless they are numbers or dates (text may be personal data); secrets cannot appear, no entry carries a connection string.
 */
final class SqlTrace
{
    private static ?string $tool = null;

    /** @var list<array<string, mixed>> */
    private static array $entries = [];

    private static int $drained = 0;

    private static bool $active = false;

    /** what is never an "execution of the assistant": its own bookkeeping, sessions and cache */
    private const IGNORED = '/\b(agent_query_logs|agent_usage|agent_messages|agent_conversations|agent_keys|sessions|cache|cache_locks|migrations)\b/i';

    public static function start(): void
    {
        self::boot();
        self::$active = true;
        self::$tool = null;
        self::$entries = [];
        self::$drained = 0;
    }

    public static function stop(): void
    {
        self::$active = false;
        self::$tool = null;
    }

    public static function active(): bool
    {
        return self::$active;
    }

    /** the tool whose code runs from now on (null = none) */
    public static function inTool(?string $name): void
    {
        self::$tool = $name;
    }

    public static function count(): int
    {
        return count(self::$entries);
    }

    /** bookkeeping reads inside a tool (the key of the result cache): not executions of the assistant */
    public static function quietly(callable $read): mixed
    {
        $tool = self::$tool;
        self::$tool = null;
        try {
            return $read();
        } finally {
            self::$tool = $tool;
        }
    }

    /** the statement of the agent connection: status ok / empty / error ($error = the category of SqlRejected: the person sees this list). $cached: answered by ResultCache, listed with source `cache` because the database did not run it */
    public static function executed(string $sql, ?int $rows, int $ms, ?string $error = null, bool $cached = false): void
    {
        if (! self::$active) {
            return;
        }
        self::add($sql, $error !== null ? 'error' : ($rows === 0 ? 'empty' : 'ok'), $rows, $ms, $error, $cached ? 'cache' : 'model');
    }

    /** rows of the entry a Laravel connection has just recorded (since $before entries existed) */
    public static function rowsSince(int $before, int $rows): void
    {
        if (self::$active && count(self::$entries) > $before && self::$entries[count(self::$entries) - 1]['rows'] === null) {
            $i = count(self::$entries) - 1;
            self::$entries[$i]['rows'] = $rows;
            self::$entries[$i]['status'] = $rows === 0 ? 'empty' : 'ok';
        }
    }

    /** the entries not yet handed out, in order */
    public static function drain(): array
    {
        $new = array_slice(self::$entries, self::$drained);
        self::$drained = count(self::$entries);

        return $new;
    }

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        return self::$entries;
    }

    private static function add(string $sql, string $status, ?int $rows, int $ms, ?string $error, string $source): void
    {
        self::$entries[] = [
            'n' => count(self::$entries) + 1,
            'tool' => self::$tool,
            'source' => $source,
            'sql' => mb_substr($sql, 0, 6000),
            'status' => $status,
            'rows' => $rows,
            'ms' => $ms,
            'error' => $error !== null ? mb_substr($error, 0, 400) : null,
        ];
    }

    private static function boot(): void
    {
        // one listener per application instance (the container is rebuilt for every request and every test)
        if (app()->bound('agent.sqltrace.listening')) {
            return;
        }
        app()->instance('agent.sqltrace.listening', true);
        DB::listen(function (QueryExecuted $q) {
            if (! self::$active || self::$tool === null || $q->connectionName === config('agent.connection', 'pgsql_agent') || $q->connectionName === 'pgsql_agent') {
                return;
            }
            $sql = ltrim($q->sql);
            if (! preg_match('/^(select|with)\b/i', $sql) || preg_match(self::IGNORED, $sql)) {
                return;
            }
            self::add(self::inline($sql, $q->bindings), 'ok', null, (int) round($q->time), null, 'server');
        });
    }

    /** the statement with its values written in, but only numbers and dates: anything else (a name, an email) stays a "?" */
    public static function inline(string $sql, array $bindings): string
    {
        $i = 0;

        return (string) preg_replace_callback('/\?/', function () use ($bindings, &$i) {
            $v = $bindings[$i++] ?? null;
            if ($v instanceof \DateTimeInterface) {
                return "'".$v->format('Y-m-d H:i:s')."'";
            }
            if (is_int($v) || is_float($v)) {
                return (string) $v;
            }
            if (is_bool($v)) {
                return $v ? 'true' : 'false';
            }
            if (is_string($v) && preg_match('/^-?\d+(\.\d+)?$/', $v)) {
                return $v;
            }
            if (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}:\d{2})?$/', $v)) {
                return "'".$v."'";
            }

            return '?';
        }, $sql);
    }
}
