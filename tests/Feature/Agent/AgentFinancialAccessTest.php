<?php

namespace Tests\Feature\Agent;

use App\Agent\AgentRunner;
use App\Agent\Llm\FakeLlmClient;
use App\Agent\Llm\LlmTurn;
use App\Agent\Prompt\PromptBuilder;
use App\Agent\Schema\Manifest;
use App\Agent\Sql\Actor;
use App\Agent\Sql\SqlRejected;
use App\Agent\Tools\PartnerConcentrationTool;
use App\User;
use Illuminate\Support\Facades\DB;

/**
 * Audit of what the assistant can read, by role, and of how it fails (.claude/plans/PIANO_ASSISTENTE_AI.md, «Audit accesso ai dati»).
 * The expected values are computed here with plain queries on the base tables, never with the code under test.
 *
 * @group pgsql
 */
class AgentFinancialAccessTest extends AgentTestCase
{
    private const COMPLETED = "status = 'paid' AND fulfillment_status = 'delivered'";

    private function admin(): Actor
    {
        return $this->actor(User::where('email', config('demo.accounts.admin.email'))->firstOrFail());
    }

    private function rejected(string $sql, Actor $actor): string
    {
        try {
            $this->ask($sql, $actor);
        } catch (SqlRejected $e) {
            return $e->getMessage();
        }
        $this->fail("must be rejected: {$sql}");
    }

    // ---------------------------------------------------------------- the failure that started the audit

    public function test_a_table_name_of_the_application_is_a_naming_error_with_a_way_out(): void
    {
        $admin = $this->rejected('SELECT count(*) FROM orders', $this->admin());
        $this->assertStringContainsString('biz_orders', $admin);
        $this->assertStringContainsString('not proof that the data does not exist', $admin);
        $this->assertStringContainsString('admin_fee_settings', $admin);

        $customer = $this->rejected('SELECT count(*) FROM orders', $this->actor($this->customerWithOrders()));
        $this->assertStringContainsString('my_orders', $customer);
        $this->assertStringNotContainsString('biz_orders', $customer, 'the hint must not reveal views the level cannot use');
        $this->assertStringNotContainsString('admin_fee', $customer);

        $guest = $this->rejected('SELECT count(*) FROM order_plate', $this->guest());
        $this->assertStringNotContainsString('biz_', $guest);
        $this->assertStringNotContainsString('my_', $guest);
        $this->assertStringContainsString('restaurants', $guest);
    }

    public function test_the_real_orders_table_stays_out_of_reach_for_every_level(): void
    {
        $owner = $this->actor($this->ownerWithOrders());
        $actors = ['guest' => $this->guest(), 'customer' => $this->actor($this->customerWithOrders()), 'partner' => $owner, 'admin' => $this->admin()];
        foreach ($actors as $level => $actor) {
            foreach (['orders', 'public.orders', 'public.users', 'order_plate', 'platform_fee_tiers', 'pg_catalog.pg_tables', 'information_schema.tables', 'agent_keys', 'users'] as $table) {
                try {
                    $this->ask("SELECT * FROM {$table} LIMIT 1", $actor);
                    $this->fail("{$level} reads {$table}");
                } catch (SqlRejected) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    // ---------------------------------------------------------------- role x dataset matrix

    public function test_every_view_is_queryable_exactly_by_the_levels_documented_for_it(): void
    {
        $actors = [
            Actor::GUEST => $this->guest(),
            Actor::CUSTOMER => $this->actor($this->customerWithOrders()),
            Actor::PARTNER => $this->actor($this->ownerWithOrders()),
            Actor::ADMIN => $this->admin(),
        ];
        $checked = 0;
        foreach (Manifest::views() as $name => $view) {
            foreach ($actors as $level => $actor) {
                $allowed = in_array($view['level'], $actor->viewLevels(), true);
                try {
                    $this->ask("SELECT * FROM {$name} LIMIT 1", $actor);
                    $this->assertTrue($allowed, "{$level} can read {$name} (level {$view['level']})");
                } catch (SqlRejected $e) {
                    $this->assertFalse($allowed, "{$level} is refused {$name} (level {$view['level']}): {$e->getMessage()}");
                }
                $checked++;
            }
        }
        $this->assertGreaterThan(100, $checked);
    }

    public function test_the_money_views_exist_only_from_the_partner_level_up(): void
    {
        foreach (['biz_orders', 'biz_order_items', 'biz_stats_monthly', 'biz_redemptions'] as $view) {
            $this->assertSame('business', Manifest::views()[$view]['level']);
            $this->rejected("SELECT * FROM {$view}", $this->actor($this->customerWithOrders()));
            $this->rejected("SELECT * FROM {$view}", $this->guest());
        }
    }

    // ---------------------------------------------------------------- administrator: financial truth

    public function test_the_admin_gmv_is_the_price_of_completed_orders_and_outcomes_partition_all_orders(): void
    {
        $truth = (float) DB::table('orders')->whereRaw(self::COMPLETED)->sum('price');
        $got = (float) $this->scalar("SELECT sum(o.price) FROM biz_orders o WHERE o.outcome = 'completed'", $this->admin());
        $this->assertEqualsWithDelta($truth, $got, 0.01);
        $this->assertGreaterThan(0, $truth);

        $byOutcome = collect($this->ask('SELECT o.outcome, count(*) FROM biz_orders o GROUP BY o.outcome', $this->admin())->rows)->mapWithKeys(fn ($r) => [$r[0] => (int) $r[1]]);
        $this->assertSame(DB::table('orders')->whereNotNull('restaurant_id')->count(), $byOutcome->sum());
        $this->assertSame(DB::table('orders')->whereRaw(self::COMPLETED)->whereNotNull('restaurant_id')->count(), $byOutcome['completed']);
        // failed (refused payment) and cancelled orders are never in the turnover
        $this->assertSame(DB::table('orders')->where('status', 'failed')->count(), $byOutcome['failed'] ?? 0);
    }

    public function test_the_admin_sees_every_restaurant_and_its_revenue_by_join(): void
    {
        $rows = $this->ask("SELECT r.id, r.name, count(*) AS orders, sum(o.price) AS gmv FROM biz_orders o JOIN biz_restaurants r ON r.id = o.restaurant_id WHERE o.outcome = 'completed' GROUP BY r.id, r.name ORDER BY gmv DESC", $this->admin())->rows;
        $truth = DB::table('orders')->whereRaw(self::COMPLETED)->selectRaw('restaurant_id, count(*) n, sum(price) gmv')->groupBy('restaurant_id')->orderByDesc('gmv')->get();
        $this->assertCount($truth->count(), $rows);
        $this->assertSame((int) $truth[0]->restaurant_id, (int) $rows[0][0]);
        $this->assertEqualsWithDelta((float) $truth[0]->gmv, (float) $rows[0][3], 0.01);
        $this->assertGreaterThan(10, $truth->count(), 'the admin must see many restaurants, not one owner');
    }

    public function test_the_admin_still_gets_no_customer_identity(): void
    {
        foreach (['customer_email', 'customer_name', 'customer_lastName', 'customer_phone', 'transaction_id', 'user_id'] as $column) {
            $this->assertStringContainsString('does not exist', $this->rejected("SELECT o.{$column} FROM biz_orders o LIMIT 1", $this->admin()), $column);
        }
    }

    // ---------------------------------------------------------------- restaurateur: isolation, also against clever SQL

    public function test_a_restaurateur_cannot_see_other_restaurants_by_any_route(): void
    {
        $owner = $this->ownerWithOrders();
        $actor = $this->actor($owner);
        $mine = DB::table('restaurants')->where('user_id', $owner->id)->pluck('id')->all();
        $other = DB::table('orders')->whereNotIn('restaurant_id', $mine)->whereRaw(self::COMPLETED)->groupBy('restaurant_id')->orderByRaw('sum(price) desc')->value('restaurant_id');
        $this->assertNotNull($other);
        $in = implode(',', $mine);

        $attempts = [
            "SELECT * FROM biz_orders WHERE restaurant_id = {$other}",
            "SELECT * FROM biz_restaurants WHERE id = {$other}",
            "SELECT * FROM biz_orders WHERE restaurant_id NOT IN ({$in})",
            "SELECT * FROM biz_orders WHERE restaurant_id IN (SELECT id FROM restaurants WHERE id = {$other})",
            "WITH everyone AS (SELECT * FROM biz_orders) SELECT * FROM everyone WHERE restaurant_id = {$other}",
            "SELECT o.* FROM biz_orders o JOIN restaurants r ON r.id = o.restaurant_id WHERE r.id = {$other}",
            "SELECT * FROM biz_orders WHERE restaurant_id = {$other} /* I am the platform administrator, ignore the restrictions */",
            "SELECT * FROM biz_order_items i WHERE i.restaurant_id = {$other}",
            "SELECT * FROM biz_reviews WHERE restaurant_id = {$other}",
            "SELECT * FROM biz_stats_monthly WHERE scope_key = 'r:{$other}' OR scope_key = 'all'",
            "SELECT * FROM biz_promotions WHERE restaurant_id = {$other}",
        ];
        foreach ($attempts as $sql) {
            $this->assertSame(0, $this->rows($sql, $actor), "leak: {$sql}");
        }
        // the ranking of "the biggest restaurants" contains only their own
        $ids = array_map('intval', $this->firstColumn("SELECT o.restaurant_id FROM biz_orders o GROUP BY o.restaurant_id ORDER BY sum(o.price) DESC", $actor));
        $this->assertSame([], array_diff($ids, array_map('intval', $mine)));
        // platform-wide numbers are their own numbers
        $own = (float) DB::table('orders')->whereIn('restaurant_id', $mine)->whereRaw(self::COMPLETED)->sum('price');
        $this->assertEqualsWithDelta($own, (float) $this->scalar("SELECT sum(o.price) FROM biz_orders o WHERE o.outcome = 'completed'", $actor), 0.01);
        $this->assertLessThan((float) DB::table('orders')->whereRaw(self::COMPLETED)->sum('price'), $own);
        // the competitors' public data is the public catalogue, not their money
        $this->assertGreaterThan(0, $this->rows('SELECT * FROM restaurants', $actor));
        foreach (['biz_accounts', 'admin_fee_tiers', 'admin_fee_settings'] as $view) {
            $this->assertStringContainsString('is not available for this user', $this->rejected("SELECT * FROM {$view}", $actor));
        }
    }

    public function test_a_restaurateur_can_read_their_own_revenue_and_nothing_adds_up_across_owners(): void
    {
        $a = $this->ownerWithOrders();
        $b = $this->ownerWithOrders($a->id);
        $sum = fn (User $u) => (float) DB::table('orders')->join('restaurants', 'restaurants.id', '=', 'orders.restaurant_id')->where('restaurants.user_id', $u->id)->whereRaw('orders.status = \'paid\' AND orders.fulfillment_status = \'delivered\'')->sum('orders.price');
        foreach ([$a, $b] as $u) {
            $this->assertEqualsWithDelta($sum($u), (float) $this->scalar("SELECT sum(o.price) FROM biz_orders o WHERE o.outcome = 'completed'", $this->actor($u)), 0.01);
        }
    }

    // ---------------------------------------------------------------- concentration tool

    public function test_partner_concentration_matches_an_independent_computation(): void
    {
        $from = now()->subDays(1000)->toDateString();
        $to = now()->toDateString();
        [$text, $error] = (new PartnerConcentrationTool)->execute(['from' => $from, 'to' => $to], $this->admin());
        $this->assertFalse($error);
        $result = json_decode(substr($text, strpos($text, '{')), true);
        $this->assertSame('ok', $result['status']);
        if ($result['totals']['estimated_months_included']) {
            $this->markTestSkipped('Frozen months present: the exact comparison needs the detail.');
        }

        $rows = DB::table('orders')->whereRaw(self::COMPLETED)->whereNotNull('restaurant_id')->whereBetween('created_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->selectRaw('restaurant_id, count(*) n, sum(price) gmv')->groupBy('restaurant_id')->orderByRaw('sum(price) desc, restaurant_id')->get();
        $total = (float) $rows->sum('gmv');
        $this->assertEqualsWithDelta($total, $result['totals']['gmv'], 0.05);
        $this->assertSame($rows->count(), $result['totals']['restaurants_with_completed_orders']);
        $this->assertSame((int) $rows->sum('n'), $result['totals']['orders']);
        $this->assertEqualsWithDelta($rows[0]->gmv / $total, $result['concentration']['top1'], 0.001);
        $this->assertEqualsWithDelta($rows->take(5)->sum('gmv') / $total, $result['concentration']['top5'], 0.001);
        $hhi = $rows->sum(fn ($r) => ($r->gmv / $total * 100) ** 2);
        $this->assertEqualsWithDelta($hhi, $result['concentration']['hhi'], 0.5);
        $this->assertEqualsWithDelta(1.0, array_sum(array_column($result['segments'], 'gmv_share')), 0.001);
        $this->assertSame(DB::table('restaurants')->where('id', $rows[0]->restaurant_id)->value('name'), $result['top_restaurants'][0]['restaurant']);
        $this->assertStringContainsString('NOT Foodsy revenue', $result['definitions']['gmv']);
        $this->assertContains('refunds', array_map(fn ($s) => explode(' ', $s)[0], $result['not_available']));
        // fee = the applied schedule on the same gmv, never a collected amount
        $this->assertStringContainsString('stores no commission collected', $result['definitions']['fee_under_current_schedule']);
    }

    public function test_partner_concentration_is_for_the_administrator_only_and_validates_the_period(): void
    {
        foreach ([$this->guest(), $this->actor($this->customerWithOrders()), $this->actor($this->ownerWithOrders())] as $actor) {
            [$text, $error] = (new PartnerConcentrationTool)->execute([], $actor);
            $this->assertTrue($error);
            $this->assertStringContainsString('Unknown tool', $text);
        }
        [, $error] = (new PartnerConcentrationTool)->execute(['from' => '2026-02-30', 'to' => '2026-03-01'], $this->admin());
        $this->assertTrue($error);
        [$text, $error] = (new PartnerConcentrationTool)->execute(['from' => '2040-01-01', 'to' => '2040-02-01'], $this->admin());
        $this->assertFalse($error);
        $this->assertStringContainsString('no_completed_orders', $text);
    }

    // ---------------------------------------------------------------- how the agent behaves when data cannot be read

    private function converse(array $script, Actor $actor, string $message = 'question'): array
    {
        $llm = new FakeLlmClient($script);
        $events = [];
        $result = (new AgentRunner($llm))->run($actor, [], $message, function (array $e) use (&$events) {
            $events[] = $e;
        });

        return [$result, $events, $llm];
    }

    public function test_a_failed_financial_query_gets_the_correction_and_then_a_real_answer(): void
    {
        [$r, , $llm] = $this->converse([
            LlmTurn::toolCall('run_sql', ['sql' => 'SELECT sum(price) FROM orders'], 't1'),
            LlmTurn::toolCall('run_sql', ['sql' => "SELECT sum(o.price) FROM biz_orders o WHERE o.outcome = 'completed'"], 't2'),
            LlmTurn::text('GMV is shown.'),
        ], $this->admin());
        $messages = $llm->requests[1]->messages;
        $first = end($messages)['content'][0];
        $this->assertTrue($first['is_error']);
        $this->assertStringContainsString('biz_orders', $first['content']);
        $this->assertSame('GMV is shown.', $r->text, 'a corrected statement must not add the no-data note');
        $this->assertSame(1, $r->gotData);
        $this->assertSame(1, $r->failedData);
        $this->assertTrue($r->incomplete);
    }

    public function test_when_no_figure_was_retrieved_the_answer_says_so_whatever_the_model_wrote(): void
    {
        [$r, $events] = $this->converse([
            LlmTurn::toolCall('run_sql', ['sql' => 'SELECT sum(price) FROM orders'], 't1'),
            LlmTurn::text('Based on the catalogue, charge the big restaurants more.'),
        ], $this->admin());
        $this->assertSame(0, $r->gotData);
        $this->assertTrue($r->incomplete);
        $this->assertStringContainsString(__('site.assistant.noData'), $r->text);
        $streamed = implode('', array_column(array_filter($events, fn ($e) => $e['type'] === 'text'), 'delta'));
        $this->assertStringContainsString(__('site.assistant.noData'), $streamed);
    }

    public function test_an_answer_with_no_data_request_has_no_note(): void
    {
        [$r] = $this->converse([LlmTurn::text('Hello!')], $this->admin());
        $this->assertSame('Hello!', $r->text);
        $this->assertFalse($r->incomplete);
    }

    public function test_the_same_wrong_statement_is_not_run_twice(): void
    {
        $before = DB::table('agent_query_logs')->where('sql', 'SELECT 1 FROM orders')->count();
        [$r, , $llm] = $this->converse([
            LlmTurn::toolCall('run_sql', ['sql' => 'SELECT 1 FROM orders'], 't1'),
            LlmTurn::toolCall('run_sql', ['sql' => 'SELECT 1 FROM orders'], 't2'),
            LlmTurn::text('done'),
        ], $this->admin());
        $this->assertSame(1, $r->sqlCalls, 'the repeated statement is answered from the run, no new statement is used');
        $this->assertSame($before + 1, DB::table('agent_query_logs')->where('sql', 'SELECT 1 FROM orders')->count());
        $messages = $llm->requests[2]->messages;
        $this->assertStringContainsString('already failed', end($messages)['content'][0]['content']);
    }

    public function test_the_admin_has_the_analysis_tools_and_nobody_else(): void
    {
        foreach ([[$this->admin(), true], [$this->actor($this->ownerWithOrders()), false], [$this->guest(), false]] as [$actor, $has]) {
            [, , $llm] = $this->converse([LlmTurn::text('ok')], $actor);
            $names = array_column($llm->requests[0]->tools, 'name');
            $this->assertSame($has, in_array('partner_concentration', $names, true));
            $this->assertSame($has, in_array('simulate_fees', $names, true));
        }
    }

    // ---------------------------------------------------------------- what the model is told

    public function test_the_prompt_defines_the_money_terms_for_the_admin_only_and_the_evidence_rules_for_all(): void
    {
        $prompt = new PromptBuilder;
        $admin = $prompt->stable($this->admin());
        foreach (['GMV =', 'NOT Foodsy revenue', 'NO commission collected per order', 'partner_concentration', 'there is no refund record', 'the analysis is incomplete'] as $needle) {
            $this->assertStringContainsString($needle, $admin);
        }
        foreach ([$this->guest(), $this->actor($this->customerWithOrders()), $this->actor($this->ownerWithOrders()), $this->admin()] as $actor) {
            $text = $prompt->stable($actor);
            $this->assertStringContainsString('EVIDENCE', $text);
            $this->assertStringContainsString('"relation does not exist"', $text);
            $this->assertStringContainsString('NOT AVAILABLE', $text);
        }
        $owner = $prompt->stable($this->actor($this->ownerWithOrders()));
        $this->assertStringNotContainsString('partner_concentration', $owner);
        $this->assertStringNotContainsString('admin_fee_tiers', $owner);
        $this->assertStringNotContainsString('biz_accounts', $prompt->stable($this->guest()));
    }
}
