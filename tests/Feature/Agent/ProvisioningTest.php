<?php

namespace Tests\Feature\Agent;

use App\Agent\Provision\Roles;
use App\Agent\Schema\Check;
use App\Agent\Schema\Manifest;
use App\Agent\Schema\SchemaBuilder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The provisioning with the privileges of PRODUCTION. Everywhere else (development, CI) the application role is a superuser, which can grant
 * and revoke anything and so hides every privilege mistake of SchemaBuilder. Here a database of its own is owned by an ordinary role
 * (no superuser, no CREATEROLE, like `foodsy` on the VM), the roles are created the way deploy/scripts/pg_agent_roles.sh does (by the
 * superuser), and the migrations, the schema `agent` included, run as that ordinary role.
 */
class ProvisioningTest extends TestCase
{
    private const DB = 'foodsy_prov_test';
    private const APP = 'foodsy_prov_app';
    private const PASSWORD = 'prov-test-only-password';

    protected $seed = false;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql' || ! DB::selectOne('SELECT rolsuper AS s FROM pg_roles WHERE rolname = current_user')->s) {
            $this->markTestSkipped('Needs PostgreSQL and a superuser connection to create a database and roles.');
        }
        $this->cleanUp();
        DB::unprepared('CREATE ROLE '.self::APP.' LOGIN PASSWORD \''.self::PASSWORD.'\' NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION');
        DB::unprepared('CREATE DATABASE '.self::DB.' OWNER '.self::APP);
        // what pg_agent_roles.sh runs as foodsy_admin: roles, memberships of the application role, settings, revoked functions
        // (on the database itself, as the script does with `psql -d foodsy`: the revoked pg_catalog functions are per database)
        config(['database.connections.pgsql_prov_admin' => array_merge(config('database.connections.pgsql'), ['database' => self::DB])]);
        foreach (Roles::statements(self::APP, self::DB, (string) config('database.connections.pgsql_agent.password') ?: 'agent-test-password') as $sql) {
            DB::connection('pgsql_prov_admin')->unprepared($sql);
        }
        config(['database.connections.pgsql_prov' => array_merge(config('database.connections.pgsql'), [
            'database' => self::DB, 'username' => self::APP, 'password' => self::PASSWORD,
        ])]);
        config(['agent.ctx_secret' => 'prov-test-only-context-secret-0123456789abcdef']);
    }

    protected function tearDown(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::purge('pgsql_prov');
            DB::purge('pgsql_prov_admin');
            $this->cleanUp();
        }
        parent::tearDown();
    }

    private function cleanUp(): void
    {
        DB::unprepared("SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '".self::DB."'");
        DB::unprepared('DROP DATABASE IF EXISTS '.self::DB);
        if (DB::selectOne("SELECT 1 AS x FROM pg_roles WHERE rolname = '".self::APP."'")) {
            // memberships and the per-database settings of the shared roles go with the application role and the database
            foreach (Manifest::roles() as $role) {
                DB::unprepared('REVOKE '.$role.' FROM '.self::APP);
            }
            DB::unprepared('DROP OWNED BY '.self::APP);
            DB::unprepared('DROP ROLE '.self::APP);
        }
    }

    private function prov(): \Illuminate\Database\Connection
    {
        return DB::connection('pgsql_prov');
    }

    public function test_the_application_role_of_production_is_an_ordinary_role()
    {
        $me = $this->prov()->selectOne('SELECT rolsuper, rolcreaterole, rolcreatedb, rolbypassrls FROM pg_roles WHERE rolname = current_user');
        $this->assertFalse($me->rolsuper || $me->rolcreaterole || $me->rolcreatedb || $me->rolbypassrls);
    }

    public function test_the_migrations_build_the_schema_as_the_ordinary_application_role()
    {
        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'pgsql_prov', '--force' => true]), Artisan::output());

        $db = $this->prov();
        $login = (string) config('agent.roles.login');
        $roles = Manifest::roles();

        // views: every one exists, belongs to its domain role and is readable by the login role (the GRANT that failed in production)
        foreach (Manifest::views() as $name => $view) {
            $owner = $db->selectOne("SELECT pg_get_userbyid(relowner) AS o FROM pg_class WHERE oid = 'agent.{$name}'::regclass")->o;
            $this->assertSame($roles[$view['owner']], $owner, "view {$name}");
            $this->assertTrue($db->selectOne('SELECT has_table_privilege(?, ?::regclass, \'SELECT\') AS ok', [$login, "agent.{$name}"])->ok, "{$login} reads agent.{$name}");
            $this->assertFalse($db->selectOne('SELECT has_table_privilege(?, ?::regclass, \'INSERT,UPDATE,DELETE\') AS ok', [$login, "agent.{$name}"])->ok);
        }

        // functions: owned by their role, closed to PUBLIC, executable where meant
        $functions = $db->select("SELECT p.oid::regprocedure::text AS sig, pg_get_userbyid(p.proowner) AS owner, has_function_privilege('public', p.oid, 'EXECUTE') AS pub, "
            ."has_function_privilege(?, p.oid, 'EXECUTE') AS login FROM pg_proc p WHERE p.pronamespace = 'agent'::regnamespace", [$login]);
        $this->assertNotEmpty($functions);
        foreach ($functions as $f) {
            $this->assertFalse($f->pub, "{$f->sig} is closed to PUBLIC");
            $this->assertTrue($f->login, "{$f->sig} is executable by {$login}");
            $this->assertContains($f->owner, array_values($roles), "{$f->sig} owner");
        }

        // base tables: row-level security on, one policy per domain role, no privilege at all for the login role
        foreach (Manifest::policies() as $table => $byRole) {
            $row = $db->selectOne('SELECT relrowsecurity FROM pg_class WHERE oid = ?::regclass', ["public.{$table}"]);
            $this->assertTrue($row->relrowsecurity, "RLS on {$table}");
            foreach ($byRole as $key => $using) {
                $this->assertNotNull($db->selectOne('SELECT 1 AS x FROM pg_policies WHERE schemaname = \'public\' AND tablename = ? AND policyname = ? AND roles = ?::name[]', [$table, 'agent_'.$key, '{'.$roles[$key].'}']), "policy agent_{$key} on {$table}");
            }
        }
        foreach (Manifest::grants() as $table => $byRole) {
            $this->assertFalse($db->selectOne("SELECT has_any_column_privilege(?, ?::regclass, 'SELECT,INSERT,UPDATE,REFERENCES') AS ok", [$login, "public.{$table}"])->ok, "{$login} on {$table}");
            foreach ($byRole as $key => $columns) {
                foreach ($columns as $column) {
                    $this->assertTrue($db->selectOne("SELECT has_column_privilege(?, ?::regclass, ?, 'SELECT') AS ok", [$roles[$key], "public.{$table}", $column])->ok, "{$roles[$key]} reads {$table}.{$column}");
                }
            }
        }

        // the perimeter checker of the health check finds nothing, and the keys are installed
        $this->assertSame([], Check::run('pgsql_prov'));
        $this->assertSame(1, (int) $db->selectOne("SELECT count(*) AS n FROM public.agent_keys WHERE purpose = 'ctx'")->n);
    }

    public function test_running_the_schema_builder_again_changes_nothing()
    {
        Artisan::call('migrate', ['--database' => 'pgsql_prov', '--force' => true]);
        $snapshot = fn () => $this->prov()->select("SELECT c.relname, c.relkind, c.relacl::text AS acl FROM pg_class c WHERE c.relnamespace = 'agent'::regnamespace ORDER BY 1, 2");
        $first = $snapshot();

        $this->assertGreaterThan(0, SchemaBuilder::apply('pgsql_prov'));

        $this->assertEquals($first, $snapshot());
        $this->assertSame([], Check::run('pgsql_prov'));
    }

    public function test_the_application_role_keeps_what_it_had_and_gets_nothing_postgresql_reserves()
    {
        $db = $this->prov();
        // the ordinary role really calls them: the provisioning takes them from the agent, not from the application
        $db->select('SELECT pg_sleep(0), pg_sleep_for(\'0s\'), pg_sleep_until(now())');
        $this->assertTrue($db->selectOne('SELECT pg_try_advisory_lock(7) AS ok')->ok);
        $this->assertTrue($db->selectOne('SELECT pg_advisory_unlock(7) AS ok')->ok);
        $db->select("SELECT pg_notify('foodsy', 'x')");
        $open = "p.proname ~ '(sleep|advisory|terminate_backend|cancel_backend)'";
        $this->assertSame([], $db->select("SELECT p.proname FROM pg_proc p WHERE {$open} AND NOT has_function_privilege(current_user, p.oid, 'EXECUTE')"));
        // reading and writing files of the server, restarting its log, its WAL: PostgreSQL keeps them from ordinary roles, and so do we
        foreach (['lo_import(text)', 'lo_export(oid,text)', 'pg_read_file(text)', 'pg_reload_conf()', 'pg_switch_wal()'] as $f) {
            $this->assertFalse($db->selectOne('SELECT has_function_privilege(current_user, ?, \'EXECUTE\') AS ok', [$f])->ok, $f);
        }
    }

    public function test_a_privilege_given_by_an_earlier_provisioning_is_taken_back()
    {
        $admin = DB::connection('pgsql_prov_admin');
        $admin->unprepared('GRANT EXECUTE ON FUNCTION lo_export(oid, text) TO '.self::APP);
        foreach (Roles::statements(self::APP, self::DB, null) as $sql) {
            $admin->unprepared($sql);
        }
        $this->assertFalse($this->prov()->selectOne("SELECT has_function_privilege(current_user, 'lo_export(oid,text)', 'EXECUTE') AS ok")->ok);
    }

    public function test_the_migration_stops_when_the_ordinary_role_finds_the_database_open()
    {
        // the roles exist (they belong to the cluster) but this database was never provisioned: a restore, a second database
        DB::connection('pgsql_prov_admin')->unprepared('GRANT EXECUTE ON FUNCTION pg_sleep(float8) TO PUBLIC');
        try {
            Artisan::call('migrate', ['--database' => 'pgsql_prov', '--force' => true]);
            $this->fail('the migration should have stopped');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('foodsy_agent can execute pg_sleep(double precision)', $e->getMessage());
            $this->assertStringContainsString('pg_agent_roles.sh --apply', $e->getMessage());
        }
        foreach (Roles::statements(self::APP, self::DB, null) as $sql) {
            DB::connection('pgsql_prov_admin')->unprepared($sql);
        }
        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'pgsql_prov', '--force' => true]), Artisan::output());
        $this->assertSame([], Check::run('pgsql_prov'));
    }

    public function test_the_provisioning_fails_when_it_is_run_by_a_role_that_cannot_revoke()
    {
        DB::connection('pgsql_prov_admin')->unprepared('GRANT EXECUTE ON FUNCTION pg_sleep(float8) TO PUBLIC');
        $statements = Roles::statements(self::APP, self::DB, null);
        $this->expectExceptionMessage('can still execute');
        $this->prov()->unprepared(end($statements));
    }
}
