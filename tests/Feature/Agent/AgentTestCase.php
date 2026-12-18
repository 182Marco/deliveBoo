<?php

namespace Tests\Feature\Agent;

use App\Agent\Schema\Manifest;
use App\Agent\Sql\Actor;
use App\Agent\Sql\ContextSigner;
use App\Agent\Sql\QueryResult;
use App\Agent\Sql\SqlExecutor;
use App\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Base of the AI-agent database tests (group pgsql). They talk to REAL PostgreSQL through the real `pgsql_agent` connection, which is
 * a separate connection: it cannot see what an uncommitted test transaction wrote. So these tests do not use RefreshDatabase; they read the
 * database seeded once per run (`migrate:fresh --seed`, then `foodsy:agent:install`, see deploy and CI) and the few things they change
 * (a ban, a hidden review) are restored in a finally block.
 */
abstract class AgentTestCase extends TestCase
{
    protected $seed = false;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('The AI agent needs PostgreSQL.');
        }
        if (! DB::selectOne("SELECT 1 AS ok FROM pg_namespace WHERE nspname = 'agent'")) {
            $this->markTestSkipped('Run `php artisan foodsy:agent:install` on this database first.');
        }
        // other tests re-align sequences inside transactions they roll back (setval is not transactional): keep the audit table's own sequence honest
        DB::statement("SELECT setval(pg_get_serial_sequence('agent_query_logs', 'id'), GREATEST((SELECT coalesce(max(id), 0) FROM agent_query_logs), 1))");
        config(['agent.ctx_secret' => (string) config('agent.ctx_secret') ?: 'test-only-agent-context-secret-0123456789abcdef']);
    }

    protected function executor(): SqlExecutor
    {
        return new SqlExecutor;
    }

    protected function guest(): Actor
    {
        return Actor::guest();
    }

    protected function actor(User|int $user): Actor
    {
        return Actor::forUser($user instanceof User ? $user : User::findOrFail($user));
    }

    protected function ask(string $sql, Actor $actor): QueryResult
    {
        return $this->executor()->run($sql, $actor);
    }

    /** @return list<mixed> the first column of every row */
    protected function firstColumn(string $sql, Actor $actor): array
    {
        return array_map(fn ($r) => $r[0], $this->ask($sql, $actor)->rows);
    }

    /** the first column of the first row (null for no row) */
    protected function scalar(string $sql, Actor $actor): mixed
    {
        return $this->ask($sql, $actor)->rows[0][0] ?? null;
    }

    protected function rows(string $sql, Actor $actor): int
    {
        return (int) $this->ask("SELECT count(*) FROM ({$sql}) q", $actor)->rows[0][0];
    }

    /**
     * Runs a statement on the agent connection WITHOUT SqlGuard (what an attacker would get if the parser were bypassed): the privileges,
     * the read-only transaction and the row-level security are all that is left. $ctx = the raw value of foodsy.ctx (null = not set).
     *
     * @return list<array<string, mixed>>
     */
    protected function raw(string $sql, ?string $ctx = null, bool $readOnly = true): array
    {
        $pdo = DB::connection('pgsql_agent')->getPdo();
        $pdo->exec($readOnly ? 'BEGIN READ ONLY' : 'BEGIN');
        try {
            if ($ctx !== null) {
                $pdo->prepare('SELECT set_config(?, ?, true)')->execute(['foodsy.ctx', $ctx]);
            }
            $stmt = $pdo->query($sql);

            return $stmt->fetchAll(\PDO::FETCH_ASSOC);
        } finally {
            $pdo->exec('ROLLBACK');
        }
    }

    protected function token(?int $userId, ?int $now = null, ?string $secret = null): string
    {
        return (new ContextSigner($secret ?? (string) config('agent.ctx_secret'), 30))->token($userId, $now);
    }

    protected function userWithRole(string $role, int $skip = 0): User
    {
        return User::where('role', $role)->whereNull('banned_at')->orderBy('id')->skip($skip)->firstOrFail();
    }

    /** a customer with orders, other than $not */
    protected function customerWithOrders(?int $not = null): User
    {
        $id = DB::table('orders')->join('users', 'users.id', '=', 'orders.user_id')->where('users.role', 'customer')->whereNull('users.banned_at')
            ->when($not, fn ($q) => $q->where('users.id', '<>', $not))->groupBy('users.id')->orderByRaw('count(*) desc')->value('users.id');

        return User::findOrFail($id);
    }

    /** a restaurateur with at least one order, other than $not (the one with most restaurants first) */
    protected function ownerWithOrders(?int $not = null): User
    {
        $id = DB::table('restaurants')->join('orders', 'orders.restaurant_id', '=', 'restaurants.id')->join('users', 'users.id', '=', 'restaurants.user_id')
            ->where('users.role', 'restaurateur')->whereNull('users.banned_at')->when($not, fn ($q) => $q->where('users.id', '<>', $not))
            ->groupBy('users.id')->orderByRaw('count(distinct restaurants.id) desc, count(*) desc')->value('users.id');

        return User::findOrFail($id);
    }

    /** every view of the schema that is queryable by a level */
    protected function viewsOf(string $level): array
    {
        return array_keys(array_filter(Manifest::views(), fn ($v) => $v['level'] === $level));
    }
}
