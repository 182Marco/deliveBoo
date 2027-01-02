<?php

namespace Tests\Feature\Agent;

use App\Agent\Provision\Roles;
use App\Agent\Schema\Check;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * The dangerous functions, one by one and with every signature the server has, called by the real role; and `foodsy:agent:check` against a
 * perimeter opened on purpose. Each hole is made in a transaction that is rolled back: nothing of it is ever committed.
 *
 * @group pgsql
 */
class AgentProtectionsTest extends AgentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (! DB::selectOne('SELECT rolsuper AS s FROM pg_roles WHERE rolname = current_user')->s) {
            $this->markTestSkipped('Needs a superuser connection to open holes on purpose.');
        }
    }

    public function test_no_signature_that_sleeps_locks_or_stops_a_connection_can_be_called(): void
    {
        $values = ['bigint' => '1::bigint', 'integer' => '1::int', 'double precision' => '0::float8', 'interval' => "'0s'::interval", 'timestamp with time zone' => 'now()'];
        // found in the catalog by what they are about, not with the list of Roles: a family missing from that list would fail here
        $functions = DB::select("SELECT p.oid::regprocedure::text AS sig, p.proname AS name, ARRAY(SELECT format_type(t, NULL) FROM unnest(p.proargtypes) WITH ORDINALITY AS a(t, n) ORDER BY n)::text AS args, "
            ."p.prorettype = 'void'::regtype AS nothing FROM pg_proc p WHERE p.proname ~ '(sleep|advisory|terminate_backend|cancel_backend)'");
        $this->assertGreaterThanOrEqual(3 + 21 + 2, count($functions));
        foreach ($functions as $f) {
            $args = array_map(fn ($t) => $values[trim($t, '"')], array_filter(explode(',', trim($f->args, '{}'))));
            try {
                $this->raw("SELECT {$f->name}(".implode(', ', $args).')', null, false);
                $this->fail("foodsy_agent can call {$f->sig}");
            } catch (\PDOException $e) {
                $this->assertSame('42501', $e->errorInfo[0], $f->sig.': '.$e->getMessage());
                $this->assertStringContainsString('permission denied for function', $e->getMessage());
            }
        }
    }

    public function test_the_agent_cannot_enter_the_system_databases(): void
    {
        $c = config('database.connections.pgsql_agent');
        foreach (Roles::SYSTEM_DATABASES as $database) {
            try {
                new \PDO("pgsql:host={$c['host']};port={$c['port']};dbname={$database}", $c['username'], $c['password']);
                $this->fail("foodsy_agent entered {$database}");
            } catch (\PDOException $e) {
                $this->assertStringContainsString('permission denied for database', $e->getMessage());
            }
        }
    }

    public static function holes(): array
    {
        $in = 'DO $do$ BEGIN EXECUTE format(\'ALTER ROLE foodsy_agent IN DATABASE %I '; // the name of the database is not known here
        $out = '\', current_database()); END $do$';

        return [
            'a lock variant granted to the role' => ['GRANT EXECUTE ON FUNCTION pg_advisory_xact_lock(bigint) TO foodsy_agent', 'foodsy_agent can execute pg_advisory_xact_lock(bigint)'],
            'a shared lock through PUBLIC' => ['GRANT EXECUTE ON FUNCTION pg_try_advisory_lock_shared(integer, integer) TO PUBLIC', 'foodsy_agent can execute pg_try_advisory_lock_shared(integer,integer)'],
            'a sleep variant through PUBLIC' => ['GRANT EXECUTE ON FUNCTION pg_sleep_until(timestamptz) TO PUBLIC', 'foodsy_agent can execute pg_sleep_until(timestamp with time zone)'],
            'terminate' => ['GRANT EXECUTE ON FUNCTION pg_terminate_backend(integer, bigint) TO foodsy_agent', 'foodsy_agent can execute pg_terminate_backend(integer,bigint)'],
            'cancel' => ['GRANT EXECUTE ON FUNCTION pg_cancel_backend(integer) TO PUBLIC', 'foodsy_agent can execute pg_cancel_backend(integer)'],
            'large objects' => ['GRANT EXECUTE ON FUNCTION lo_create(oid) TO foodsy_agent', 'foodsy_agent can execute lo_create(oid)'],
            'membership' => ['GRANT agent_biz TO foodsy_agent', 'foodsy_agent is a member of a role (or has members)'],
            'bypassrls' => ['ALTER ROLE foodsy_agent BYPASSRLS', 'foodsy_agent has rolbypassrls'],
            'no connection limit' => ['ALTER ROLE foodsy_agent CONNECTION LIMIT -1', 'foodsy_agent has no sensible connection limit (-1)'],
            'writable by default' => [$in.'SET default_transaction_read_only = off'.$out, 'foodsy_agent has default_transaction_read_only = off in this database, not on'],
            'no timeout' => [$in.'RESET statement_timeout'.$out, 'foodsy_agent has statement_timeout = the server default in this database, not 5s'],
            'no limit to the temporary files' => [$in.'SET temp_file_limit = -1'.$out, 'foodsy_agent has temp_file_limit = -1 in this database, not 65536'],
            'every setting lost (a cloned database)' => [$in.'RESET ALL'.$out, 'foodsy_agent has lock_timeout = the server default in this database, not 1s'],
            'may lift the limit by itself' => ['GRANT SET ON PARAMETER temp_file_limit TO foodsy_agent', 'foodsy_agent can change temp_file_limit'],
            'system database' => ['GRANT CONNECT ON DATABASE postgres TO PUBLIC', 'foodsy_agent can connect to the database postgres'],
            'template' => ['GRANT CONNECT ON DATABASE template1 TO foodsy_agent', 'foodsy_agent can connect to the database template1'],
            'a view of the superuser' => ['ALTER VIEW agent.biz_orders OWNER TO CURRENT_USER', 'agent.biz_orders is owned by '],
            'a function of the superuser' => ['ALTER FUNCTION agent.uid() OWNER TO CURRENT_USER', 'agent.uid is owned by '],
            'row-level security off' => ['ALTER TABLE public.orders DISABLE ROW LEVEL SECURITY', 'public.orders has no row-level security'],
            'a policy too many' => ['CREATE POLICY everybody ON public.orders FOR SELECT TO agent_biz USING (true)', 'policy everybody on orders is not in the manifest'],
            'a policy missing' => ['DROP POLICY agent_own ON public.orders', 'policy agent_own on orders is missing'],
            'a table' => ['GRANT SELECT (email) ON public.users TO PUBLIC', 'foodsy_agent has a privilege on public.users'],
            'a table in another schema' => ['CREATE SCHEMA hole; CREATE TABLE hole.t (a int); GRANT SELECT ON hole.t TO foodsy_agent', 'foodsy_agent has a privilege on hole.t'],
            'a definer function elsewhere' => ['CREATE FUNCTION public.hole() RETURNS int LANGUAGE sql SECURITY DEFINER AS \'select 1\'', 'foodsy_agent can execute hole(), a SECURITY DEFINER function'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('holes')]
    public function test_the_check_fails_on_a_perimeter_opened_on_purpose(string $sql, string $problem): void
    {
        DB::beginTransaction();
        try {
            DB::unprepared($sql);
            $found = Check::run();
            $this->assertNotEmpty(array_filter($found, fn ($p) => str_starts_with($p, $problem)), "expected \"{$problem}\", found: ".implode(' | ', $found));
            $this->assertSame(1, Artisan::call('foodsy:agent:check'));
            $this->assertStringContainsString($problem, Artisan::output());
        } finally {
            DB::rollBack();
        }
    }

    public function test_the_check_passes_on_the_perimeter_as_provisioned(): void
    {
        $this->assertSame([], Check::run());
        $this->assertSame([], Check::session());
        $this->assertSame(0, Artisan::call('foodsy:agent:check'), Artisan::output());
    }

    public function test_every_hole_of_the_functions_and_of_the_settings_is_closed_by_the_provisioning(): void
    {
        DB::beginTransaction();
        try {
            DB::unprepared('GRANT EXECUTE ON FUNCTION pg_sleep(float8), pg_advisory_lock_shared(bigint) TO PUBLIC, foodsy_agent');
            DB::unprepared('GRANT CONNECT ON DATABASE postgres TO PUBLIC; ALTER ROLE foodsy_agent BYPASSRLS CONNECTION LIMIT -1');
            DB::unprepared('DO $do$ BEGIN EXECUTE format(\'ALTER ROLE foodsy_agent IN DATABASE %I RESET ALL\', current_database()); END $do$');
            $this->assertNotSame([], Check::protections());
            foreach (Roles::statements(DB::selectOne('SELECT current_user AS u')->u, DB::getDatabaseName(), null) as $sql) {
                DB::unprepared($sql);
            }
            $this->assertSame([], Check::run());
        } finally {
            DB::rollBack();
        }
    }
}
