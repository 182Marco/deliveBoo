<?php

namespace Tests\Feature\Agent;

use App\Agent\AgentRunner;
use App\Agent\Llm\FakeLlmClient;
use App\Agent\Llm\LlmTurn;
use App\Agent\Sql\Actor;
use App\Agent\Sql\PlanGuard;
use App\Agent\Sql\SqlExecutor;
use App\Agent\Sql\SqlRejected;
use App\Agent\Tools\RevenueOpportunitiesTool;
use App\User;

/**
 * The server-side checks on the free SQL of a restaurateur, on the real PostgreSQL. The seeded test database is small, so
 * the worst case (a very large account) is obtained by lowering the limits, not by seeding 170k orders.
 *
 * @group pgsql
 */
class AgentPartnerGuardTest extends AgentTestCase
{
    private function owner(): User
    {
        return User::where('email', config('demo.accounts.restaurateur.email'))->firstOrFail();
    }

    private function largeAccount(): void
    {
        config(['agent.sql.partner_guard' => ['max_customer_ref_rows' => 1, 'max_correlated_orders' => 1]]);
    }

    private function refusal(string $sql, Actor $actor): ?SqlRejected
    {
        try {
            // the executor as the tool of the model builds it
            (new SqlExecutor(planGuard: new PlanGuard))->run($sql, $actor);
        } catch (SqlRejected $e) {
            return $e;
        }

        return null;
    }

    public function test_risky_statements_of_a_large_account_get_a_reason_and_a_way_out(): void
    {
        $this->largeAccount();
        $actor = $this->actor($this->owner());
        $other = (int) \DB::table('restaurants')->where('user_id', '<>', $actor->userId)->value('id');
        foreach ([
            'guard_customers' => "SELECT count(DISTINCT customer_ref) FROM biz_orders WHERE outcome = 'completed'",
            'guard_correlated' => 'SELECT count(*) FILTER (WHERE NOT EXISTS (SELECT 1 FROM biz_orders h WHERE h.restaurant_id = o.restaurant_id AND h.created_at < o.created_at)) AS n FROM biz_orders o',
            'guard_fanout' => "SELECT sum(o.price) FROM biz_orders o JOIN biz_order_items i ON i.order_id = o.id WHERE o.outcome = 'completed'",
            'guard_outcome' => 'SELECT restaurant_id, sum(price) FROM biz_orders GROUP BY 1',
            'guard_restaurant' => "SELECT count(*) FROM biz_orders WHERE restaurant_id = {$other}",
        ] as $reason => $sql) {
            $e = $this->refusal($sql, $actor);
            $this->assertSame($reason, $e?->reason, $sql);
            $this->assertStringStartsWith('Refused:', $e->getMessage());
        }
    }

    public function test_bounded_aggregates_run_and_stay_inside_the_account(): void
    {
        $actor = $this->actor($this->owner());
        $mine = \DB::table('restaurants')->where('user_id', $actor->userId)->pluck('id')->all();
        // no restaurant filter in the statement: the row-level security scopes it
        $ids = $this->firstColumn("SELECT restaurant_id FROM biz_orders WHERE outcome = 'completed' GROUP BY restaurant_id", $actor);
        $this->assertNotEmpty($ids);
        $this->assertSame([], array_diff($ids, $mine));
        $list = implode(',', $mine);
        $this->assertNull($this->refusal("SELECT restaurant_id, sum(price), count(*) FROM biz_orders WHERE outcome = 'completed' AND restaurant_id IN ({$list}) GROUP BY 1", $actor));
        $this->assertNull($this->refusal("SELECT count(DISTINCT customer_ref) FROM biz_orders WHERE outcome = 'completed' AND local_date >= DATE '2026-09-01'", $actor));
    }

    public function test_the_checks_are_for_the_restaurateur_only(): void
    {
        $this->largeAccount();
        $admin = $this->actor(User::where('email', config('demo.accounts.admin.email'))->firstOrFail());
        $this->assertNull($this->refusal('SELECT restaurant_id, sum(price) FROM biz_orders GROUP BY 1', $admin));
        // isolation does not depend on the guard: without it the database still gives no row of another account
        $actor = $this->actor($this->owner());
        $other = (int) \DB::table('restaurants')->where('user_id', '<>', $actor->userId)->value('id');
        $this->assertSame(0, $this->rows("SELECT * FROM biz_orders WHERE restaurant_id = {$other}", $actor));
    }

    public function test_a_returned_cut_result_says_not_to_total_it(): void
    {
        config(['agent.sql.max_rows.partner' => 2]);
        [$text, $error] = (new \App\Agent\Tools\RunSqlTool)->execute(['sql' => 'SELECT id FROM biz_orders'], $this->actor($this->owner()));
        $this->assertFalse($error);
        $this->assertStringContainsString('INCOMPLETE', $text);
    }

    public function test_a_covered_question_uses_the_server_tool_and_no_free_sql(): void
    {
        [$result, $events, $llm] = $this->converse([LlmTurn::toolCall(RevenueOpportunitiesTool::NAME, [], 't1'), LlmTurn::text('I recommend …')], 'How can I raise my revenue?');
        $this->assertSame(0, $result->sqlCalls);
        $this->assertNotContains('model', array_column(array_filter($events, fn ($e) => $e['type'] === 'query'), 'source'));
        $this->assertStringContainsString('revenue_opportunities is the FIRST choice', $llm->requests[0]->system[0]['text']);
    }

    public function test_a_refused_statement_reaches_the_model_as_advice_and_the_answer_goes_on(): void
    {
        $sql = 'SELECT restaurant_id, sum(price) FROM biz_orders GROUP BY 1';
        [$result, $events, $llm] = $this->converse([
            LlmTurn::toolCall('run_sql', ['sql' => $sql], 't1'),
            LlmTurn::toolCall('run_sql', ['sql' => "SELECT restaurant_id, sum(price) FROM biz_orders WHERE outcome = 'completed' GROUP BY 1"], 't2'),
            LlmTurn::text('Done.'),
        ], 'Revenue per restaurant of all time?');
        $messages = $llm->requests[1]->messages;
        $this->assertStringContainsString("Add WHERE outcome = 'completed'", end($messages)['content'][0]['content']);
        $this->assertNotContains('error', array_column($events, 'type'));
        $this->assertSame('Done.', $result->text);
    }

    private function converse(array $script, string $question): array
    {
        $llm = new FakeLlmClient($script);
        $events = [];
        $result = (new AgentRunner($llm))->run($this->actor($this->owner()), [], $question, function (array $e) use (&$events) {
            $events[] = $e;
        });

        return [$result, $events, $llm];
    }
}
