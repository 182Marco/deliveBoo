<?php

namespace Tests\Feature\Agent;

use App\Agent\Provision\Roles;
use App\Agent\Schema\Check;
use App\Agent\Schema\Manifest;
use App\Agent\Sql\Actor;
use App\Agent\Sql\SqlExecutor;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * What a suite on one brand-new database cannot see: a second database of the same cluster, and a database that comes from a dump.
 * Real databases, a real pg_dump / pg_restore, real sessions of foodsy_agent.
 *
 * @group pgsql
 */
class AgentClusterTest extends AgentTestCase
{
    private const DATABASES = ['foodsy_cluster_one', 'foodsy_cluster_two', 'foodsy_cluster_restore'];

    protected function setUp(): void
    {
        parent::setUp();
        if (! DB::selectOne('SELECT rolsuper AS s FROM pg_roles WHERE rolname = current_user')->s) {
            $this->markTestSkipped('Needs a superuser connection to create databases.');
        }
        $this->dropAll();
    }

    protected function tearDown(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $this->dropAll();
        }
        parent::tearDown();
    }

    private function dropAll(): void
    {
        foreach (self::DATABASES as $name) {
            DB::purge("owner_{$name}");
            DB::purge("agent_{$name}");
            DB::unprepared("DROP DATABASE IF EXISTS {$name} WITH (FORCE)");
        }
    }

    /** a new database, with the connection of the application (superuser here) and the one of the agent */
    private function create(string $name): void
    {
        DB::unprepared("CREATE DATABASE {$name} TEMPLATE template0");
        config([
            "database.connections.owner_{$name}" => ['database' => $name] + config('database.connections.pgsql'),
            "database.connections.agent_{$name}" => ['database' => $name] + config('database.connections.pgsql_agent'),
        ]);
    }

    private function dangerousFor(string $name): array
    {
        return array_column(DB::connection("owner_{$name}")->select('SELECT p.oid::regprocedure::text AS sig FROM pg_proc p WHERE '.Roles::dangerous()
            ." AND has_function_privilege('foodsy_agent', p.oid, 'EXECUTE')"), 'sig');
    }

    private function as(?int $userId, string $sql, string $name): mixed
    {
        return (new SqlExecutor(connection: "agent_{$name}"))->run($sql, $userId === null ? Actor::guest() : $this->actor($userId))->rows[0][0];
    }

    /** one value, straight on the agent's connection: no guard, no executor, only what the database allows */
    private function bare(?int $userId, string $sql, string $name): mixed
    {
        $pdo = DB::connection("agent_{$name}")->getPdo();
        $pdo->prepare('SELECT set_config(?, ?, false)')->execute(['foodsy.ctx', $userId === null ? '' : $this->token($userId)]);

        return $pdo->query($sql)->fetchColumn();
    }

    public function test_every_database_of_a_cluster_is_protected_although_the_roles_already_exist(): void
    {
        foreach (['foodsy_cluster_one', 'foodsy_cluster_two'] as $name) {
            $this->create($name);
            $this->assertNotEmpty($this->dangerousFor($name), 'a new database starts open: this is what the migration must close');
            $this->assertSame(0, Artisan::call('migrate', ['--database' => "owner_{$name}", '--force' => true]), Artisan::output());
        }
        // looked at together at the end: protecting the second must not have undone the first
        foreach (['foodsy_cluster_one', 'foodsy_cluster_two'] as $name) {
            $this->assertSame([], $this->dangerousFor($name), $name);
            $this->assertSame([], Check::run("owner_{$name}"), $name);
            $this->assertSame([], Check::session("agent_{$name}"), $name);
            foreach (['pg_sleep(0)', 'pg_advisory_xact_lock_shared(1)', 'pg_terminate_backend(1)'] as $call) {
                try {
                    $this->bare(null, "SELECT {$call}", $name);
                    $this->fail("{$call} in {$name}");
                } catch (\PDOException $e) {
                    $this->assertSame('42501', $e->errorInfo[0]);
                }
            }
        }
        // and the database the suite runs on is as it was
        $this->assertSame([], Check::run());
    }

    public function test_a_restore_without_owners_leaks_is_noticed_and_is_repaired(): void
    {
        $name = 'foodsy_cluster_restore';
        $this->restore($name, ['--no-owner']);
        $owner = "owner_{$name}";

        $admin = $this->userWithRole('admin')->id;
        $partner = $this->ownerWithOrders()->id;
        $customer = $this->customerWithOrders()->id;
        $orders = DB::table('orders')->count();
        $mine = DB::table('orders')->whereIn('restaurant_id', DB::table('restaurants')->where('user_id', $partner)->select('id'))->count();
        $this->assertTrue($mine > 0 && $mine < $orders);

        // the defect of the audit: the views belong to the superuser, and a session without an identity reads everything
        $this->assertTrue(DB::connection($owner)->selectOne("SELECT bool_and(r.rolsuper) AS s FROM pg_class c JOIN pg_roles r ON r.oid = c.relowner WHERE c.relnamespace = 'agent'::regnamespace AND c.relkind = 'v'")->s);
        $this->assertSame($orders, (int) $this->bare(null, 'SELECT count(*) FROM agent.biz_orders', $name));
        $problems = Check::run($owner);
        foreach (Manifest::viewNames() as $view) {
            $this->assertNotEmpty(array_filter($problems, fn ($p) => str_starts_with($p, "agent.{$view} is owned by ")), $view);
        }
        $this->assertContains('agent.biz_orders shows rows to a session without an identity', Check::session("agent_{$name}"));

        // the repair of the runbook
        $default = config('database.default');
        config(['database.default' => $owner]);
        try {
            $this->assertSame(1, Artisan::call('foodsy:agent:check'));
            $this->assertSame(0, Artisan::call('foodsy:agent:install'), Artisan::output());
        } finally {
            config(['database.default' => $default]);
        }
        DB::purge("agent_{$name}");      // the settings of the role are read at login
        $this->assertIsolated($name, $admin, $partner, $customer, $orders, $mine);
    }

    public function test_a_restore_with_the_owners_keeps_the_isolation_and_needs_only_the_provisioning(): void
    {
        $name = 'foodsy_cluster_restore';
        $this->restore($name, []);
        // the rows are already safe; the settings of the sessions are not in a dump
        $this->assertSame(0, (int) $this->bare(null, 'SELECT count(*) FROM agent.biz_orders', $name));
        $this->assertContains('foodsy_agent has default_transaction_read_only = the server default in this database, not on', Check::run("owner_{$name}"));
        foreach (Roles::statements(DB::selectOne('SELECT current_user AS u')->u, $name, null) as $sql) {
            DB::connection("owner_{$name}")->unprepared($sql);
        }
        DB::purge("agent_{$name}");
        $partner = $this->ownerWithOrders()->id;
        $this->assertIsolated($name, $this->userWithRole('admin')->id, $partner, $this->customerWithOrders()->id, DB::table('orders')->count(),
            DB::table('orders')->whereIn('restaurant_id', DB::table('restaurants')->where('user_id', $partner)->select('id'))->count());
    }

    private function assertIsolated(string $name, int $admin, int $partner, int $customer, int $orders, int $mine): void
    {
        $this->assertSame([], Check::run("owner_{$name}"));
        $this->assertSame([], Check::session("agent_{$name}"));
        $db = DB::connection("owner_{$name}");
        foreach (Manifest::views() as $view => $v) {
            $super = $db->selectOne('SELECT r.rolsuper OR r.rolbypassrls AS s, r.rolname AS o FROM pg_class c JOIN pg_roles r ON r.oid = c.relowner WHERE c.oid = ?::regclass', ["agent.{$view}"]);
            $this->assertFalse($super->s, $view);
            $this->assertSame(Manifest::roles()[$v['owner']], $super->o, $view);
        }

        // guest: nothing reserved, the public menu as always
        foreach (['me', 'my_orders', 'biz_orders', 'biz_accounts', 'biz_reviews'] as $view) {
            $this->assertSame(0, (int) $this->bare(null, "SELECT count(*) FROM agent.{$view}", $name), "guest: {$view}");
        }
        $this->assertSame(DB::table('restaurants')->count(), (int) $this->as(null, 'SELECT count(*) FROM restaurants', $name));

        // restaurateur: own restaurants only, and nothing when asking for the others by id
        $ids = DB::table('restaurants')->where('user_id', $partner)->pluck('id')->implode(',');
        $this->assertSame($mine, (int) $this->as($partner, 'SELECT count(*) FROM biz_orders', $name));
        $this->assertSame(0, (int) $this->bare($partner, "SELECT count(*) FROM agent.biz_orders WHERE restaurant_id NOT IN ({$ids})", $name));
        $this->assertSame(0, (int) $this->bare($partner, 'SELECT count(*) FROM agent.biz_accounts', $name));

        // customer: own orders only
        $this->assertSame(DB::table('orders')->where('user_id', $customer)->count(), (int) $this->as($customer, 'SELECT count(*) FROM my_orders', $name));
        $this->assertSame(0, (int) $this->bare($customer, 'SELECT count(*) FROM agent.biz_orders', $name));

        // the platform admin still sees everything
        $this->assertSame($orders, (int) $this->as($admin, 'SELECT count(*) FROM biz_orders', $name));
        $this->assertSame(DB::table('users')->count(), (int) $this->as($admin, 'SELECT count(*) FROM biz_accounts', $name));
        $this->assertSame(DB::table('restaurants')->count(), (int) $this->as($admin, 'SELECT count(*) FROM biz_restaurants', $name));
    }

    /** the database the suite runs on, through a custom-format dump like the ones of deploy/scripts/pg_backup.sh */
    private function restore(string $name, array $options): void
    {
        $c = config('database.connections.pgsql');
        $server = ['-h', $c['host'], '-p', (string) $c['port'], '-U', $c['username']];
        $env = ['PGPASSWORD' => $c['password']];
        $version = new Process(['pg_restore', '--version']);
        if ($version->run() !== 0) {
            // never silently green where it matters
            $this->assertFalse(getenv('CI'), 'pg_dump and pg_restore are required in the CI');
            $this->markTestSkipped('Needs pg_dump and pg_restore (docker/dev/Dockerfile installs them).');
        }
        $this->create($name);
        $dump = tempnam(sys_get_temp_dir(), 'foodsy-dump-');
        try {
            (new Process(['pg_dump', ...$server, '-Fc', '-f', $dump, $c['database']], null, $env, null, 120))->mustRun();
            (new Process(['pg_restore', ...$server, '-d', $name, '--exit-on-error', ...$options, $dump], null, $env, null, 120))->mustRun();
        } finally {
            @unlink($dump);
        }
    }
}
