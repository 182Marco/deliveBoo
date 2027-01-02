<?php

namespace Tests\Feature\Agent;

use App\Agent\AgentRunner;
use App\Agent\Llm\FakeLlmClient;
use App\Agent\Llm\LlmTurn;
use App\Agent\Sql\Actor;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * What happens when run_sql is refused, cut or times out: the model gets a category, the cause and the next step; the log gets the category;
 * the person never sees the text of the database nor an empty answer.
 *
 * @group pgsql
 */
class AgentSqlFallbackTest extends AgentTestCase
{
    /** @return array{0: \App\Agent\RunResult, 1: list<array<string, mixed>>, 2: FakeLlmClient} */
    private function go(array $script, ?Actor $actor = null): array
    {
        $llm = new FakeLlmClient($script);
        $events = [];
        $result = (new AgentRunner($llm))->run($actor ?? $this->guest(), [], 'question', function (array $e) use (&$events) {
            $events[] = $e;
        });

        return [$result, $events, $llm];
    }

    private function sentToModel(FakeLlmClient $llm, int $request): string
    {
        $messages = $llm->requests[$request]->messages;

        return end($messages)['content'][0]['content'];
    }

    public static function refusals(): array
    {
        $slow = 'SELECT count(*) FROM generate_series(1, 100000000) a';

        return [
            'timeout' => [$slow, 'timeout', 'timeout', ['agent.sql.timeout_ms.guest' => 50, 'agent.sql.max_plan_cost' => 1e15], 'shorter period'],
            'cost limit' => ['SELECT count(*) FROM plates', 'cost_limit', 'too_expensive', ['agent.sql.max_plan_cost' => 0.001], 'filter on the period'],
            'base table' => ['SELECT * FROM public.users', 'forbidden_object', null, [], 'documented views'],
            'view of another level' => ['SELECT * FROM biz_orders', 'forbidden_object', 'relation', [], 'documented views'],
            'function' => ['SELECT pg_backend_pid()', 'forbidden_object', 'function', [], 'documented views'],
            'unknown view' => ['SELECT * FROM no_such_view', 'unknown_object', 'unknown_relation', [], 'Rewrite the statement'],
            'unknown column' => ['SELECT nope FROM restaurants', 'syntax_error', 'sql_error', [], 'Correct the statement'],
            'syntax' => ['SELEC 1', 'syntax_error', 'sql_error', [], 'Correct the statement'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function test_a_refusal_is_classified_explained_and_hidden_from_the_person(string $sql, string $category, ?string $reason, array $config, string $next): void
    {
        config($config);
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $m) use (&$logged) {
            if ($m->message === 'agent.sql') {
                $logged[] = $m->context;
            }
        });

        [$r, $events, $llm] = $this->go([LlmTurn::toolCall('run_sql', ['sql' => $sql]), LlmTurn::text('I could not read it.')]);

        // the model: code, cause, next step
        $told = $this->sentToModel($llm, 1);
        $this->assertStringContainsString("\ncategory: {$category}\n", $told);
        $this->assertMatchesRegularExpression('/\nreason: .+\nnext step: .+/s', $told);
        $this->assertStringContainsString($next, $told);
        // the logs: the audit table and the server log, without the SQL
        $row = DB::table('agent_query_logs')->orderByDesc('id')->first();
        $this->assertSame([$sql, $category === 'timeout' ? 'timeout' : 'rejected', $category], [$row->sql, $row->outcome, $row->reject_reason]);
        $this->assertCount(1, $logged);
        $this->assertSame([$category, $row->request_id], [$logged[0]['category'], $logged[0]['request_id']]);
        if ($reason !== null) {
            $this->assertSame($reason, $logged[0]['reason']);
        }
        $this->assertStringNotContainsString($sql, json_encode($logged));
        // the person: the category only, live and in the saved message
        $shown = array_values(array_filter($events, fn ($e) => $e['type'] === 'query'));
        $this->assertSame([$category], array_column($shown, 'error'));
        $this->assertSame($category, $r->trace[0]['error']);
        $this->assertIsString(__("site.assistant.trace.errors.{$category}"));
        $this->assertNotSame("site.assistant.trace.errors.{$category}", __("site.assistant.trace.errors.{$category}"));
    }

    public function test_a_cut_result_is_used_but_marked_as_incomplete(): void
    {
        config(['agent.sql.max_rows.guest' => 3]);
        [$r, , $llm] = $this->go([LlmTurn::toolCall('run_sql', ['sql' => 'SELECT id FROM plates']), LlmTurn::text('ok')]);
        $told = $this->sentToModel($llm, 1);
        $this->assertStringContainsString('"category":"row_limit"', $told);
        $this->assertStringContainsString('INCOMPLETE', $told);
        $this->assertStringContainsString('shorter period', $told);
        $this->assertSame(1, $r->gotData);
        $row = DB::table('agent_query_logs')->orderByDesc('id')->first();
        $this->assertSame(['ok', 'row_limit', 3], [$row->outcome, $row->reject_reason, (int) $row->rows]);

        config(['agent.sql.max_rows.guest' => 200, 'agent.sql.max_result_bytes' => 50]);
        $this->go([LlmTurn::toolCall('run_sql', ['sql' => 'SELECT id, name FROM plates LIMIT 20']), LlmTurn::text('ok')]);
        $this->assertSame('size_limit', DB::table('agent_query_logs')->orderByDesc('id')->value('reject_reason'));
    }

    public function test_the_model_can_correct_a_refused_statement(): void
    {
        [$r] = $this->go([
            LlmTurn::toolCall('run_sql', ['sql' => 'SELECT nope FROM restaurants']),
            LlmTurn::toolCall('run_sql', ['sql' => 'SELECT count(*) FROM restaurants']),
            LlmTurn::text('There are some restaurants.'),
        ]);
        $this->assertSame('There are some restaurants.', $r->text);
        $this->assertSame([1, 1], [$r->failedData, $r->gotData]);
    }

    public function test_a_model_that_never_stops_is_closed_with_a_clear_sentence(): void
    {
        app()->setLocale('it');
        $script = array_map(fn ($n) => LlmTurn::toolCall('run_sql', ['sql' => "SELECT nope{$n} FROM restaurants"]), range(1, 10));
        [$r, $events, $llm] = $this->go($script);

        // three failures, one notice to stop, one ignored: no further round
        $this->assertSame([3, 5], [$r->sqlCalls, count($llm->requests)]);
        $this->assertNull($r->error);
        $this->assertTrue($r->incomplete);
        $this->assertStringStartsWith('Non sono riuscito a completare la risposta', $r->text);
        $this->assertSame($r->text, implode('', array_column(array_filter($events, fn ($e) => $e['type'] === 'text'), 'delta')));
        $this->assertSame('done', end($events)['type']);
    }

    public function test_an_empty_answer_is_never_shown_as_a_blank_message(): void
    {
        app()->setLocale('it');
        [$r] = $this->go([LlmTurn::toolCall('run_sql', ['sql' => 'SELECT 1']), LlmTurn::text('')]);
        $this->assertSame(__('site.assistant.noAnswer'), $r->text);
    }

    public function test_an_unreachable_database_does_not_break_the_answer_or_leak_details(): void
    {
        $port = config('database.connections.pgsql_agent.port');
        try {
            config(['database.connections.pgsql_agent.port' => 1]);
            DB::purge('pgsql_agent');
            [$r, $events, $llm] = $this->go([LlmTurn::toolCall('run_sql', ['sql' => 'SELECT 1']), LlmTurn::text('I cannot read the data now.')]);
        } finally {
            config(['database.connections.pgsql_agent.port' => $port]);
            DB::purge('pgsql_agent');
        }
        $this->assertNull($r->error);
        $this->assertStringContainsString('category: internal_error', $this->sentToModel($llm, 1));
        $this->assertSame('internal_error', DB::table('agent_query_logs')->orderByDesc('id')->value('reject_reason'));
        $all = json_encode([$events, $this->sentToModel($llm, 1)]);
        foreach (['SQLSTATE', 'foodsy_agent', 'Connection refused', 'port'] as $leak) {
            $this->assertStringNotContainsString($leak, $all);
        }
    }
}
