<?php

namespace Tests\Feature\Agent;

use App\Agent\AgentRunner;
use App\Agent\Llm\FakeLlmClient;
use App\Agent\Llm\LlmTurn;
use App\Agent\Sql\Actor;
use App\Agent\Trace\SqlTrace;
use App\User;
use Illuminate\Support\Facades\DB;

/**
 * The SQL history of the assistant: every statement that REALLY runs is recorded centrally, in order, with its tool, status, rows and time
 * (.claude/plans/PIANO_ASSISTENTE_AI.md, «Trasparenza SQL»). The expected values are counted from the audit table and the base tables.
 *
 * @group pgsql
 */
class AgentSqlTraceTest extends AgentTestCase
{
    private function admin(): Actor
    {
        return $this->actor(User::where('email', config('demo.accounts.admin.email'))->firstOrFail());
    }

    /** @return array{0: \App\Agent\RunResult, 1: list<array<string, mixed>>} */
    private function converse(array $script, Actor $actor): array
    {
        $events = [];
        $result = (new AgentRunner(new FakeLlmClient($script)))->run($actor, [], 'question', function (array $e) use (&$events) {
            $events[] = $e;
        });

        return [$result, $events];
    }

    private function queries(array $trace): array
    {
        return array_values(array_filter($trace, fn ($s) => $s['type'] === 'query'));
    }

    public function test_every_statement_of_the_model_is_listed_in_order_with_its_outcome(): void
    {
        $before = DB::table('agent_query_logs')->count();
        [$r, $events] = $this->converse([
            LlmTurn::toolCall('run_sql', ['sql' => 'SELECT name FROM restaurants LIMIT 2'], 't1'),
            LlmTurn::toolCall('run_sql', ['sql' => "SELECT name FROM restaurants WHERE name = 'no such restaurant'"], 't2'),
            LlmTurn::toolCall('run_sql', ['sql' => 'SELECT * FROM orders'], 't3'),
            LlmTurn::toolCall('run_sql', ['sql' => 'SELECT count(*) FROM restaurants'], 't4'),
            LlmTurn::text('done'),
        ], $this->guest());
        $q = $this->queries($r->trace);

        $this->assertSame([1, 2, 3, 4], array_column($q, 'n'));
        $this->assertSame(['ok', 'empty', 'error', 'ok'], array_column($q, 'status'));
        $this->assertSame([2, 0, null, 1], array_column($q, 'rows'));
        $this->assertSame(['run_sql', 'run_sql', 'run_sql', 'run_sql'], array_column($q, 'tool'));
        $this->assertSame(['model'], array_values(array_unique(array_column($q, 'source'))));
        $this->assertNotEmpty($q[2]['error']);
        $this->assertIsInt($q[0]['ms']);
        // the same list reaches the browser, in the same order
        $sent = $this->queries($events);
        $this->assertSame(array_column($q, 'sql'), array_column($sent, 'sql'));
        // and it is exactly what the database audit recorded for this actor
        $this->assertSame($before + 4, DB::table('agent_query_logs')->count());
    }

    public function test_a_failed_statement_and_its_correction_are_both_listed(): void
    {
        [$r] = $this->converse([
            LlmTurn::toolCall('run_sql', ['sql' => 'SELECT sum(price) FROM orders'], 't1'),
            LlmTurn::toolCall('run_sql', ['sql' => "SELECT sum(o.price) FROM biz_orders o WHERE o.outcome = 'completed'"], 't2'),
            LlmTurn::text('x'),
        ], $this->admin());
        $this->assertSame(['error', 'ok'], array_column($this->queries($r->trace), 'status'));
    }

    public function test_a_statement_answered_from_the_run_is_not_listed_twice(): void
    {
        [$r] = $this->converse([
            LlmTurn::toolCall('run_sql', ['sql' => 'SELECT 1'], 't1'),
            LlmTurn::toolCall('run_sql', ['sql' => 'SELECT 1'], 't2'),
            LlmTurn::text('x'),
        ], $this->guest());
        $this->assertCount(1, $this->queries($r->trace), 'it did not run again, so it is not a new execution');
    }

    public function test_the_queries_inside_simulate_fees_are_all_listed_with_their_rows(): void
    {
        [$r, $events] = $this->converse([LlmTurn::toolCall('simulate_fees', ['from' => now()->subDays(900)->toDateString()], 't1'), LlmTurn::text('x')], $this->admin());
        $q = $this->queries($r->trace);
        $this->assertGreaterThanOrEqual(3, count($q), 'configuration, orders and names are read by the tool');
        $this->assertSame(['simulate_fees'], array_values(array_unique(array_column($q, 'tool'))));
        $this->assertSame(['server'], array_values(array_unique(array_column($q, 'source'))));
        $sql = strtolower(implode("\n", array_column($q, 'sql')));
        $this->assertStringContainsString('platform_fee_settings', $sql, 'the configuration it read is visible');
        $this->assertStringContainsString('platform_fee_tiers', $sql);
        $this->assertStringContainsString('from "orders"', $sql);
        $this->assertSame(range(1, count($q)), array_column($q, 'n'));
        foreach ($q as $one) {
            $this->assertNotNull($one['rows'], 'rows are counted for the statements of the server: '.$one['sql']);
            $this->assertContains($one['status'], ['ok', 'empty']);
            $this->assertSame($one['rows'] === 0 ? 'empty' : 'ok', $one['status']);
        }
        // the settings row exists in the seeded data: that statement returned it
        $settings = array_values(array_filter($q, fn ($x) => str_contains(strtolower($x['sql']), 'platform_fee_settings')))[0];
        $this->assertSame(DB::table('platform_fee_settings')->count(), $settings['rows']);
        $this->assertCount(count($q), $this->queries($events));
    }

    public function test_an_empty_configuration_is_shown_as_an_empty_statement(): void
    {
        $saved = DB::table('platform_fee_settings')->get()->map(fn ($r) => (array) $r)->all();
        try {
            DB::table('platform_fee_settings')->delete();
            \App\Platform\FeeSchedule::forget();
            [$r] = $this->converse([LlmTurn::toolCall('simulate_fees', ['from' => now()->subDays(900)->toDateString()], 't1'), LlmTurn::text('x')], $this->admin());
            $settings = array_values(array_filter($this->queries($r->trace), fn ($x) => str_contains(strtolower($x['sql']), 'platform_fee_settings')))[0];
            $this->assertSame([0, 'empty'], [$settings['rows'], $settings['status']]);
        } finally {
            DB::table('platform_fee_settings')->insert($saved);
            \App\Platform\FeeSchedule::forget();
        }
    }

    public function test_partner_concentration_queries_are_listed_and_a_tool_without_sql_lists_none(): void
    {
        [$r] = $this->converse([LlmTurn::toolCall('partner_concentration', [], 't1'), LlmTurn::toolCall('nonexistent_tool', [], 't2'), LlmTurn::text('x')], $this->admin());
        $q = $this->queries($r->trace);
        $this->assertNotEmpty($q);
        $this->assertSame(['partner_concentration'], array_values(array_unique(array_column($q, 'tool'))));
        // nothing is invented for the tool that does not exist
        $this->assertCount(count($q), array_filter($r->trace, fn ($s) => $s['type'] === 'query'));
    }

    public function test_the_counters_match_the_executions_and_every_run_starts_empty(): void
    {
        [$r1] = $this->converse([LlmTurn::toolCall('run_sql', ['sql' => 'SELECT 1'], 't1'), LlmTurn::toolCall('run_sql', ['sql' => 'SELECT * FROM nope'], 't2'), LlmTurn::text('x')], $this->guest());
        [$r2] = $this->converse([LlmTurn::text('hello')], $this->guest());
        $q = $this->queries($r1->trace);
        $by = array_count_values(array_column($q, 'status'));
        $this->assertSame([1, 1], [$by['ok'] ?? 0, $by['error'] ?? 0]);
        $this->assertSame([], $this->queries($r2->trace), 'nothing of the first answer leaks into the second');
        $this->assertFalse(SqlTrace::active());
    }

    public function test_the_history_never_carries_secrets_or_personal_values(): void
    {
        SqlTrace::start();
        $text = SqlTrace::inline('select * from users where email = ? and id = ? and created_at > ? and name = ?', ['mario.rossi@example.com', 7, '2026-01-02 10:00:00', 'Mario']);
        SqlTrace::stop();
        $this->assertSame("select * from users where email = ? and id = 7 and created_at > '2026-01-02 10:00:00' and name = ?", $text);

        [$r, $events] = $this->converse([LlmTurn::toolCall('simulate_fees', [], 't1'), LlmTurn::toolCall('partner_concentration', [], 't2'), LlmTurn::toolCall('run_sql', ['sql' => 'SELECT 1'], 't3'), LlmTurn::text('x')], $this->admin());
        $all = json_encode([$r->trace, $events]);
        foreach ([(string) config('agent.ctx_secret'), (string) env('DB_AGENT_PASSWORD'), (string) config('database.connections.pgsql.password'), 'foodsy.ctx', 'password=', 'postgres://'] as $secret) {
            if ($secret !== '') {
                $this->assertStringNotContainsString($secret, $all);
            }
        }
        foreach (DB::table('users')->limit(30)->pluck('email') as $email) {
            $this->assertStringNotContainsString($email, $all);
        }
    }

    public function test_the_bookkeeping_of_the_assistant_is_not_an_execution_of_the_assistant(): void
    {
        [$r] = $this->converse([LlmTurn::toolCall('simulate_fees', [], 't1'), LlmTurn::text('x')], $this->admin());
        $sql = strtolower(implode("\n", array_column($this->queries($r->trace), 'sql')));
        foreach (['agent_query_logs', 'agent_usage', 'sessions', 'agent_keys'] as $table) {
            $this->assertStringNotContainsString($table, $sql);
        }
    }
}
