<?php

namespace Tests\Feature\Agent;

use App\Agent\AgentRunner;
use App\Agent\Llm\FakeLlmClient;
use App\Agent\Llm\LlmTurn;
use App\Agent\Sql\Actor;
use App\Agent\Sql\QueryResult;
use App\Agent\Sql\ResultCache;
use App\Agent\Sql\SqlExecutor;
use App\Agent\Sql\SqlRejected;
use App\Analytics\DataVersion;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * The cache of run_sql results: reused only for the same account, scope, statement and data, never for a refused statement.
 *
 * @group pgsql
 */
class AgentResultCacheTest extends AgentTestCase
{
    /** @var list<?string> cache_hit / cache_miss / null (not cacheable) of every line of the log */
    private array $log = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent.sql.cache_seconds' => 60]);
        Cache::flush();
        Event::listen(MessageLogged::class, function (MessageLogged $m) {
            if ($m->message === 'agent.sql') {
                $this->log[] = $m->context['cache'];
            }
        });
    }

    protected function executor(): SqlExecutor
    {
        return new SqlExecutor(cache: new ResultCache);
    }

    private function key(string $sql, Actor $actor): ?string
    {
        return (new ResultCache)->key($sql, $actor, null, 'pgsql_agent');
    }

    public function test_the_same_statement_of_the_same_account_is_a_hit_with_the_same_result(): void
    {
        $actor = $this->actor($this->ownerWithOrders());
        $sql = "SELECT outcome, count(*) AS n, sum(price) AS total, 1.0::float8 AS f, true AS b, NULL AS x FROM biz_orders WHERE outcome = 'completed' GROUP BY outcome";
        $before = DB::table('agent_query_logs')->count();
        $first = $this->ask($sql, $actor);
        $second = $this->ask("select outcome,  count(*) as n, sum(price) as total, 1.0::float8 as f, TRUE as b, null as x\nfrom biz_orders where outcome = 'completed' group by outcome;", $actor);

        $this->assertSame([ResultCache::MISS, ResultCache::HIT], $this->log);
        $this->assertNotEmpty($first->rows);
        $this->assertSame([$first->columns, $first->rows, $first->truncated, $first->limit], [$second->columns, $second->rows, $second->truncated, $second->limit]);
        $this->assertSame($before + 2, DB::table('agent_query_logs')->count(), 'a hit is audited too');
    }

    public function test_a_cut_result_is_still_marked_as_cut_from_the_cache(): void
    {
        config(['agent.sql.max_rows.guest' => 3]);
        $this->ask('SELECT id FROM plates', $this->guest());
        $hit = $this->ask('SELECT id FROM plates', $this->guest());
        $this->assertSame([ResultCache::MISS, ResultCache::HIT], $this->log);
        $this->assertSame([true, 'row_limit', 3], [$hit->truncated, $hit->limit, count($hit->rows)]);
    }

    public function test_the_same_statement_never_crosses_accounts_or_roles(): void
    {
        $a = $this->ownerWithOrders();
        $b = $this->ownerWithOrders($a->id);
        $customer = $this->customerWithOrders();
        $actors = ['a' => $this->actor($a), 'b' => $this->actor($b), 'admin' => $this->actor($this->userWithRole('admin')), 'customer' => $this->actor($customer),
            'other customer' => $this->actor($this->customerWithOrders($customer->id)), 'guest' => $this->guest()];

        foreach (['SELECT count(*), sum(price) FROM biz_orders' => ['a', 'b', 'admin'], 'SELECT id FROM my_orders ORDER BY id' => ['customer', 'other customer', 'a'], 'SELECT count(*) FROM plates' => array_keys($actors)] as $sql => $who) {
            $this->log = [];
            foreach ($who as $name) {
                $live = (new SqlExecutor)->run($sql, $actors[$name]);
                $this->assertSame($live->rows, $this->ask($sql, $actors[$name])->rows, "{$name}: first");
                $this->assertSame($live->rows, $this->ask($sql, $actors[$name])->rows, "{$name}: again");
            }
            // the uncached reference leaves no line, unless its result was cut
            $this->assertSame(count($who), count(array_keys($this->log, ResultCache::MISS, true)), $sql);
            $this->assertSame(count($who), count(array_keys($this->log, ResultCache::HIT, true)), $sql);
        }
        $keys = array_map(fn ($actor) => $this->key('SELECT 1', $actor), $actors);
        $this->assertCount(count($actors), array_unique($keys));
        // the same account presented at another level is another scope
        $this->assertNotSame($this->key('SELECT 1', Actor::of($a->id, Actor::PARTNER)), $this->key('SELECT 1', Actor::of($a->id, Actor::ADMIN)));
        // a view of another level stays refused after somebody else's result was cached
        $this->expectException(SqlRejected::class);
        $this->ask('SELECT count(*), sum(price) FROM biz_orders', $this->guest());
    }

    public function test_two_keys_in_the_same_slot_never_read_each_other(): void
    {
        $cache = new ResultCache;
        // same first 8 digits = same slot
        [$one, $two] = [str_repeat('a', 64), str_repeat('a', 63).'b'];
        $cache->put($one, new QueryResult([], [['secret']], false, 1, 1.0));
        $this->assertSame([['secret']], $cache->get($one)->rows);
        $this->assertNull($cache->get($two));
        $raw = json_encode(array_map(fn ($i) => Cache::get("agent.sql.{$i}"), range(0, 255)));
        $this->assertStringNotContainsString('secret', $raw, 'encrypted at rest');
    }

    public function test_a_refused_statement_is_never_cached(): void
    {
        $cost = config('agent.sql.max_plan_cost');
        $cases = [
            ['SELECT nope FROM restaurants', []], ['SELECT * FROM public.users', []], ['SELECT count(*) FROM plates', ['agent.sql.max_plan_cost' => 0.001]],
            ['SELECT count(*) FROM generate_series(1, 100000000) a', ['agent.sql.timeout_ms.guest' => 50, 'agent.sql.max_plan_cost' => 1e15]],
        ];
        foreach ($cases as [$sql, $config]) {
            config($config);
            $this->log = [];
            foreach ([1, 2] as $_) {
                try {
                    $this->ask($sql, $this->guest());
                    $this->fail("should have been refused: {$sql}");
                } catch (SqlRejected) {
                }
            }
            $this->assertSame([ResultCache::MISS, ResultCache::MISS], $this->log, $sql);
            $this->assertNull((new ResultCache)->get($this->key($sql, $this->guest())), $sql);
            config(['agent.sql.max_plan_cost' => $cost]);
        }
    }

    public function test_it_can_be_skipped_by_parameter_by_configuration_and_for_what_must_be_live(): void
    {
        $sql = 'SELECT count(*) FROM restaurants';
        $this->ask($sql, $this->guest());
        $this->executor()->run($sql, $this->guest(), fresh: true);
        $this->assertSame([ResultCache::MISS], $this->log, 'a fresh read does not touch the cache');

        foreach (['SELECT status FROM plate_allergen_safety LIMIT 1', 'SELECT * FROM "plate_dietary_tags" LIMIT 1', 'SELECT name FROM ingredients LIMIT 1', 'SELECT model FROM admin_fee_settings'] as $live) {
            $this->assertNull($this->key($live, $this->actor($this->userWithRole('admin'))), $live);
        }
        config(['agent.sql.cache_seconds' => 0]);
        $this->assertNull($this->key($sql, $this->guest()));
    }

    public function test_the_entry_expires(): void
    {
        $this->ask('SELECT 1', $this->guest());
        $this->travel(61)->seconds();
        $this->ask('SELECT 1', $this->guest());
        $this->assertSame([ResultCache::MISS, ResultCache::MISS], $this->log);
    }

    public function test_a_ban_a_role_a_restaurant_or_new_orders_change_the_key_at_once(): void
    {
        $owner = $this->ownerWithOrders();
        $actor = $this->actor($owner);
        $sql = 'SELECT count(*) FROM biz_orders';
        $key = $this->key($sql, $actor);
        // the key reads the application connection, so an uncommitted change is enough here
        $change = function (callable $write) use ($sql, $actor) {
            DB::beginTransaction();
            try {
                $write();
                DataVersion::forget();

                return $this->key($sql, $actor);
            } finally {
                DB::rollBack();
                DataVersion::forget();
            }
        };
        $this->assertNull($change(fn () => DB::table('users')->where('id', $owner->id)->update(['banned_at' => now()])));
        $this->assertNotSame($key, $change(fn () => DB::table('users')->where('id', $owner->id)->update(['role' => 'customer'])));
        $this->assertNotSame($key, $change(fn () => DB::table('restaurants')->where('user_id', $owner->id)->limit(1)->update(['user_id' => null])));
        $this->assertNotSame($key, $change(fn () => DB::table('orders')->where('id', DB::table('orders')->max('id'))->update(['updated_at' => now()->addYear()])));
        $this->assertSame($key, $this->key($sql, $actor), 'nothing changed: same key');
    }

    public function test_normalising_never_merges_different_statements(): void
    {
        $n = fn (string $sql) => ResultCache::normalize($sql);
        $this->assertSame($n('SELECT  A FROM b'), $n("select a\nfrom B"));
        foreach ([["SELECT 'A'", "SELECT 'a'"], ["SELECT 'a  b'", "SELECT 'a b'"], ['SELECT 1 AS "A"', 'SELECT 1 AS "a"'], ["SELECT 1 -- x\n+ 1", 'SELECT 1 -- x + 1'], ["SELECT 'it''s  A'", "SELECT 'it''s a'"], ["SELECT E'\\'A'", "SELECT E'\\'a'"], ['SELECT $$A$$', 'SELECT $$a$$']] as [$one, $two]) {
            $this->assertNotSame($n($one), $n($two), $one);
        }
    }

    public function test_the_second_answer_uses_the_cache_and_the_trace_says_so(): void
    {
        $go = function () {
            $r = (new AgentRunner(new FakeLlmClient([LlmTurn::toolCall('run_sql', ['sql' => 'SELECT count(*) FROM restaurants']), LlmTurn::text('ok')])))->run($this->actor($this->ownerWithOrders()), [], 'q', fn () => null);

            return array_map(fn ($s) => [$s['tool'], $s['source'], $s['status'], $s['rows']], $r->trace);
        };
        $this->assertSame([['run_sql', 'model', 'ok', 1]], $go(), 'the reads that build the key are not listed');
        $this->assertSame([['run_sql', 'cache', 'ok', 1]], $go());
    }
}
