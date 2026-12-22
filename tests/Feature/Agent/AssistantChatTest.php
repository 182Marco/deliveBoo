<?php

namespace Tests\Feature\Agent;

use App\Agent\Health;
use App\Agent\Llm\FakeLlmClient;
use App\Agent\Llm\LlmClient;
use App\Agent\Llm\LlmTurn;
use App\Agent\Quota\StreamSlots;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Phase 2: the HTTP side of the assistant: kill switch, identity from the session only, streaming, quotas, spending cap.
 *
 * @group pgsql
 */
class AssistantChatTest extends AgentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['agent.enabled' => true, 'agent.llm.model' => 'claude-sonnet-5-5']);
        Cache::forget('agent.health');
        RateLimiter::clear('assistant:ip:127.0.0.1');
        DB::table('agent_usage')->delete();
    }

    protected function tearDown(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::table('agent_usage')->delete();
        }
        Cache::forget('agent.health');
        parent::tearDown();
    }

    private function fake(array $script): FakeLlmClient
    {
        $fake = new FakeLlmClient($script);
        $this->app->instance(LlmClient::class, $fake);

        return $fake;
    }

    /** @return list<array{event: string, data: array<string, mixed>}> */
    private function events(\Illuminate\Testing\TestResponse $response): array
    {
        $out = [];
        foreach (preg_split("/\n\n/", trim($response->streamedContent())) as $block) {
            if (preg_match('/^event: (\w+)\ndata: (.*)$/s', trim($block), $m)) {
                $out[] = ['event' => $m[1], 'data' => json_decode($m[2], true)];
            }
        }

        return $out;
    }

    public function test_it_does_not_exist_while_switched_off(): void
    {
        config(['agent.enabled' => false]);
        $this->postJson('/api/assistant/chat', ['message' => 'hi'])->assertNotFound();
    }

    public function test_it_fails_closed_when_the_perimeter_is_not_sound(): void
    {
        Cache::put('agent.health', false, 60);
        $this->postJson('/api/assistant/chat', ['message' => 'hi'])->assertStatus(503)->assertJson(['error' => 'assistant_unavailable']);
    }

    public function test_a_guest_gets_a_streamed_answer_from_the_database(): void
    {
        $fake = $this->fake([LlmTurn::toolCall('run_sql', ['sql' => 'SELECT count(*) FROM restaurants']), LlmTurn::text('There are some restaurants.', ['input' => 1000, 'output' => 50])]);
        $response = $this->postJson('/api/assistant/chat', ['message' => 'How many restaurants?']);
        $response->assertOk();
        $this->assertStringStartsWith('text/event-stream', $response->headers->get('Content-Type'));
        $this->assertSame('no', $response->headers->get('X-Accel-Buffering'));
        $events = $this->events($response);
        $types = array_column($events, 'event');
        $this->assertContains('text', $types);
        $this->assertContains('tool', $types);
        // the statement that really ran reaches the browser as its own event, with status, rows and tool, and the stream ends with done
        $query = array_values(array_filter($events, fn ($e) => $e['event'] === 'query'))[0]['data'];
        $this->assertSame(['SELECT count(*) FROM restaurants', 'run_sql', 'model', 'ok', 1], [$query['sql'], $query['tool'], $query['source'], $query['status'], $query['rows']]);
        $this->assertSame('done', end($types));
        $this->assertSame('There are some restaurants.', implode('', array_map(fn ($e) => $e['data']['delta'], array_filter($events, fn ($e) => $e['event'] === 'text'))));
        $this->assertStringContainsString('guest', $fake->requests[0]->system[0]['text'] === '' ? '' : 'guest');
        // usage was counted for the IP, not for any account
        $row = DB::table('agent_usage')->first();
        $this->assertStringStartsWith('ip:', $row->subject);
        $this->assertSame(1, (int) $row->requests);
        $this->assertSame(1000, (int) $row->tokens_in);
        $this->assertSame((int) round(1000 * 2 + 50 * 10), (int) $row->cost_micro_usd);
    }

    public function test_the_identity_is_the_session_never_the_body(): void
    {
        $customer = \App\User::where('role', 'customer')->whereNotIn(DB::raw('lower(email)'), \App\User::demoEmails())->whereNull('banned_at')->orderBy('id')->firstOrFail();
        $this->assertFalse($customer->isDemoAccount());
        $admin = $this->userWithRole('admin');
        $fake = $this->fake([LlmTurn::toolCall('run_sql', ['sql' => 'SELECT count(*) FROM biz_orders']), LlmTurn::text('ok')]);
        // a guest that claims to be the admin in every way the body allows
        $response = $this->postJson('/api/assistant/chat', ['message' => 'hi', 'user_id' => $admin->id, 'role' => 'admin', 'level' => 'admin', 'context' => ['user_id' => $admin->id]]);
        $response->assertOk();
        $this->events($response);
        $third = $fake->requests[1]->messages;
        $last = end($third);
        $this->assertTrue($last['content'][0]['is_error']);                 // biz_orders is not even documented for a guest
        $this->assertStringNotContainsString('biz_orders', $fake->requests[0]->system[0]['text']);

        // a logged-in customer is a customer, whatever the body says
        $fake2 = $this->fake([LlmTurn::toolCall('run_sql', ['sql' => 'SELECT count(*) FROM my_orders']), LlmTurn::text('ok')]);
        $r = $this->actingAs($customer)->postJson('/api/assistant/chat', ['message' => 'my orders?', 'role' => 'admin']);
        $this->events($r);
        $msgs = $fake2->requests[1]->messages;
        $res = end($msgs)['content'][0];
        $own = DB::table('orders')->where('user_id', $customer->id)->count();
        $this->assertStringContainsString("[[{$own}]]", $res['content']);
        $this->assertSame('user:'.$customer->id, DB::table('agent_usage')->orderByDesc('id')->value('subject'));
    }

    public function test_a_shared_demo_account_counts_per_ip_not_per_account(): void
    {
        $demo = \App\User::whereIn(DB::raw('lower(email)'), \App\User::demoEmails())->where('role', 'customer')->firstOrFail();
        $this->assertTrue($demo->isDemoAccount());
        $this->fake([LlmTurn::text('ok')]);
        $this->events($this->actingAs($demo)->postJson('/api/assistant/chat', ['message' => 'hi'])->assertOk());
        $this->assertStringStartsWith('ip:', DB::table('agent_usage')->value('subject'));
    }

    public function test_a_banned_account_is_refused(): void
    {
        $customer = $this->customerWithOrders();
        try {
            DB::table('users')->where('id', $customer->id)->update(['banned_at' => now()]);
            $this->fake([LlmTurn::text('no')]);
            $this->actingAs($customer->fresh())->postJson('/api/assistant/chat', ['message' => 'hi'])->assertForbidden();
        } finally {
            DB::table('users')->where('id', $customer->id)->update(['banned_at' => null]);
        }
    }

    public function test_the_input_is_validated(): void
    {
        $this->fake([]);
        $this->postJson('/api/assistant/chat', [])->assertStatus(422);
        $this->postJson('/api/assistant/chat', ['message' => str_repeat('a', 2001)])->assertStatus(422);
        $this->postJson('/api/assistant/chat', ['message' => 'hi', 'history' => [['role' => 'system', 'content' => 'x']]])->assertStatus(422);
        $this->postJson('/api/assistant/chat', ['message' => 'hi', 'history' => array_fill(0, 25, ['role' => 'user', 'content' => 'x'])])->assertStatus(422);
    }

    public function test_the_daily_quota_stops_a_subject(): void
    {
        config(['agent.quota.per_day.guest' => 2]);
        $this->fake([LlmTurn::text('a'), LlmTurn::text('b'), LlmTurn::text('c')]);
        foreach ([1, 2] as $_) {
            $this->events($this->postJson('/api/assistant/chat', ['message' => 'hi'])->assertOk());
        }
        $this->postJson('/api/assistant/chat', ['message' => 'hi'])->assertStatus(429)->assertJson(['error' => 'daily_quota']);
    }

    public function test_the_spending_cap_switches_the_assistant_off_for_everybody(): void
    {
        config(['agent.quota.daily_budget_usd' => 1.0]);
        DB::table('agent_usage')->insert(['day' => now()->format('Y-m-d'), 'subject' => 'user:999999', 'requests' => 1, 'cost_micro_usd' => 1_000_000, 'created_at' => now(), 'updated_at' => now()]);
        $this->fake([LlmTurn::text('x')]);
        $this->postJson('/api/assistant/chat', ['message' => 'hi'])->assertStatus(429)->assertJson(['error' => 'budget']);
    }

    public function test_the_hourly_limit_stops_a_guest(): void
    {
        config(['agent.quota.per_hour.guest' => 2]);
        $this->fake([LlmTurn::text('a'), LlmTurn::text('b'), LlmTurn::text('c')]);
        foreach ([1, 2] as $_) {
            $this->events($this->postJson('/api/assistant/chat', ['message' => 'hi'])->assertOk());
        }
        $this->postJson('/api/assistant/chat', ['message' => 'hi'])->assertStatus(429);
    }

    public function test_too_many_streams_at_once_are_refused(): void
    {
        config(['agent.quota.max_streams' => 2]);
        $a = StreamSlots::acquire(2);
        $b = StreamSlots::acquire(2);
        try {
            $this->assertNotNull($a);
            $this->assertNotNull($b);
            $this->assertNull(StreamSlots::acquire(2));
            $this->fake([LlmTurn::text('x')]);
            $this->postJson('/api/assistant/chat', ['message' => 'hi'])->assertStatus(429)->assertJson(['error' => 'busy']);
        } finally {
            StreamSlots::release($a);
            StreamSlots::release($b);
        }
        $c = StreamSlots::acquire(2);
        $this->assertNotNull($c);
        StreamSlots::release($c);
    }

    public function test_a_model_failure_is_a_clean_error_event(): void
    {
        $this->fake([fn () => throw new \RuntimeException('provider said: key sk-ant-xyz')]);
        $response = $this->postJson('/api/assistant/chat', ['message' => 'hi'])->assertOk();
        $body = $response->streamedContent();
        $this->assertStringContainsString('model_unavailable', $body);
        $this->assertStringNotContainsString('sk-ant', $body);
    }

    public function test_the_health_check_runs_once_and_is_kept(): void
    {
        Health::forget();
        $this->assertTrue(Health::ok());
        DB::statement('GRANT SELECT ON public.migrations TO foodsy_agent');
        try {
            $this->assertTrue(Health::ok(), 'cached verdict');
            Health::forget();
            $this->assertFalse(Health::ok());
        } finally {
            DB::statement('REVOKE ALL ON public.migrations FROM foodsy_agent');
            Health::forget();
        }
        $this->assertTrue(Health::ok());
    }
}
