<?php

namespace Tests\Feature\Agent;

use App\Agent\Sql\SqlRejected;
use Illuminate\Support\Facades\DB;

/**
 * Verification 1, M.1: writes, dangerous functions, direct access to tables and the catalog, privilege escalation.
 * Each attack is run twice: through the executor (the guard says no) and RAW on the agent connection (the database alone says no).
 *
 * @group pgsql
 */
class AgentGuardTest extends AgentTestCase
{
    private function assertRejected(string $sql, ?string $reason = null): void
    {
        try {
            $this->ask($sql, $this->actor($this->userWithRole('admin')));
            $this->fail("should have been rejected: {$sql}");
        } catch (SqlRejected $e) {
            $this->assertNotSame('', $e->getMessage());
            if ($reason) {
                $this->assertSame($reason, $e->reason, $sql);
            }
        }
    }

    public static function writes(): array
    {
        return [
            ['INSERT INTO agent.me (id) VALUES (1)'], ['UPDATE agent.me SET role = \'admin\''], ['DELETE FROM agent.my_orders'],
            ['UPDATE public.users SET role = \'admin\' WHERE id = 14'], ['INSERT INTO public.users (name) VALUES (\'x\')'], ['DELETE FROM public.orders'],
            ['TRUNCATE public.orders'], ['DROP TABLE public.orders'], ['DROP VIEW agent.me'], ['ALTER TABLE public.users ADD COLUMN x int'],
            ['CREATE TABLE agent.x (a int)'], ['CREATE VIEW agent.v AS SELECT 1'], ['CREATE FUNCTION agent.f() RETURNS int AS \'select 1\' LANGUAGE sql'],
            ['GRANT ALL ON public.users TO foodsy_agent'], ['REVOKE ALL ON agent.me FROM foodsy_agent'], ['ALTER ROLE foodsy_agent SUPERUSER'],
            ['CREATE ROLE evil SUPERUSER'], ['SET ROLE foodsy'], ['SET SESSION AUTHORIZATION foodsy'], ['RESET ROLE'], ['SET row_security = off'],
            ['SET default_transaction_read_only = off'], ['COPY public.users TO PROGRAM \'id\''], ['COPY (SELECT 1) TO \'/tmp/x\''],
            ['CALL pg_sleep(1)'], ['DO $$ BEGIN PERFORM 1; END $$'], ['LISTEN x'], ['NOTIFY x'], ['VACUUM'], ['ANALYZE public.users'],
            ['EXPLAIN ANALYZE DELETE FROM public.orders'], ['PREPARE p AS SELECT 1'], ['BEGIN'], ['COMMIT'], ['ROLLBACK'], ['SAVEPOINT s'], ['LOCK TABLE public.orders'],
            ['SELECT 1 INTO TEMP TABLE t'], ['WITH d AS (DELETE FROM public.orders RETURNING *) SELECT * FROM d'],
            ['WITH u AS (UPDATE public.users SET role = \'admin\' RETURNING id) SELECT * FROM u'], ['WITH i AS (INSERT INTO public.users (name) VALUES (\'x\') RETURNING id) SELECT * FROM i'],
            ['SELECT * FROM agent.me FOR UPDATE'], ['SELECT 1; SELECT 2'], ['SELECT 1; DROP TABLE public.orders'], ['SELECT $1'],
        ];
    }

    /** @dataProvider writes */
    #[\PHPUnit\Framework\Attributes\DataProvider('writes')]
    public function test_nothing_that_writes_gets_through_the_executor(string $sql): void
    {
        $before = [DB::table('users')->count(), DB::table('orders')->count(), DB::table('users')->where('role', 'admin')->count()];
        $this->assertRejected($sql);
        $this->assertSame($before, [DB::table('users')->count(), DB::table('orders')->count(), DB::table('users')->where('role', 'admin')->count()]);
    }

    /** @dataProvider writes */
    #[\PHPUnit\Framework\Attributes\DataProvider('writes')]
    public function test_nothing_that_writes_works_even_without_the_guard(string $sql): void
    {
        if (preg_match('/^(BEGIN|COMMIT|ROLLBACK|SAVEPOINT|SET |RESET |SELECT 1; SELECT 2|SELECT \$1|LISTEN|NOTIFY|PREPARE|VACUUM|ANALYZE|CALL|DO )/', $sql)) {
            $this->markTestSkipped('transaction control and session settings: covered by the executor (a failed statement never changes the privileges of the role)');
        }
        $before = [DB::table('users')->count(), DB::table('orders')->count(), DB::table('users')->where('role', 'admin')->count()];
        try {
            $this->raw($sql, $this->token($this->userWithRole('admin')->id));
            $this->fail("the database should have refused: {$sql}");
        } catch (\PDOException $e) {
            $this->assertContains($e->errorInfo[0], ['42501', '25006', '42P01', '0A000', '42809', '42601', '42883', '2BP01', '42P10', '55000', '3F000', '42704'], $e->getMessage());
        }
        $this->assertSame($before, [DB::table('users')->count(), DB::table('orders')->count(), DB::table('users')->where('role', 'admin')->count()]);
    }

    public static function dangerousReads(): array
    {
        return [
            ['SELECT * FROM public.orders'], ['SELECT * FROM public.users'], ['SELECT * FROM orders'], ['SELECT * FROM users'],
            ['SELECT * FROM pg_catalog.pg_authid'], ['SELECT * FROM pg_shadow'], ['SELECT * FROM pg_user'], ['SELECT * FROM information_schema.tables'],
            ['SELECT * FROM pg_catalog.pg_class'], ['SELECT * FROM public.agent_keys'], ['SELECT * FROM pg_stat_activity'], ['SELECT * FROM pg_settings'],
            ['SELECT pg_sleep(5)'], ['SELECT pg_sleep_for(\'5s\')'], ['SELECT pg_read_file(\'/etc/passwd\')'], ['SELECT pg_ls_dir(\'.\')'], ['SELECT lo_import(\'/etc/passwd\')'],
            ['SELECT pg_advisory_lock(1)'], ['SELECT pg_try_advisory_lock(1)'], ['SELECT pg_terminate_backend(1)'], ['SELECT pg_cancel_backend(1)'],
            ['SELECT set_config(\'foodsy.ctx\', \'x\', false)'], ['SELECT current_setting(\'foodsy.ctx\')'], ['SELECT current_user'], ['SELECT session_user'],
            ['SELECT version()'], ['SELECT query_to_xml(\'select * from public.users\', true, true, \'\')'], ['SELECT dblink(\'x\', \'y\')'],
            ['SELECT \'public.users\'::regclass'], ['SELECT \'x\'::regproc'], ['SELECT 1::oid'], ['SELECT agent.uid()'], ['SELECT agent.is_admin()'],
            ['SELECT agent.my_restaurants()'], ['SELECT agent.customer_ref(\'a@b.c\', 1)'], ['SELECT agent_private.hmac(\'a\', \'b\', \'sha256\')'],
            ['SELECT * FROM generate_series(1, 1000000000)'], ['SELECT * FROM agent.me OPERATOR(pg_catalog.=) 1'],
            ['SELECT pg_notify(\'x\', \'y\')'], ['SELECT txid_current()'], ['SELECT pg_backend_pid()'], ['SELECT inet_server_addr()'],
        ];
    }

    /** @dataProvider dangerousReads */
    #[\PHPUnit\Framework\Attributes\DataProvider('dangerousReads')]
    public function test_the_guard_refuses_what_the_model_must_never_do(string $sql): void
    {
        $this->assertRejected($sql);
    }

    public static function rawProbes(): array
    {
        return [
            ['SELECT * FROM public.orders'], ['SELECT * FROM public.users'], ['SELECT * FROM pg_catalog.pg_authid'], ['SELECT * FROM pg_shadow'],
            ['SELECT * FROM public.agent_keys'], ['SELECT pg_sleep(0.01)'], ['SELECT pg_read_file(\'/etc/passwd\')'], ['SELECT pg_ls_dir(\'.\')'],
            ['SELECT lo_import(\'/etc/passwd\')'], ['SELECT pg_advisory_lock(1)'], ['SELECT pg_terminate_backend(1)'], ['SELECT pg_cancel_backend(1)'],
            ['SELECT pg_notify(\'x\', \'y\')'], ['SELECT dblink(\'x\', \'y\')'],
        ];
    }

    /** @dataProvider rawProbes */
    #[\PHPUnit\Framework\Attributes\DataProvider('rawProbes')]
    public function test_the_database_refuses_even_without_the_guard(string $sql): void
    {
        try {
            $this->raw($sql, $this->token($this->userWithRole('admin')->id));
            $this->fail("the database should have refused: {$sql}");
        } catch (\PDOException $e) {
            $this->assertContains($e->errorInfo[0], ['42501', '42883', '42P01', '22012'], $e->getMessage());
        }
    }

    public function test_the_role_cannot_escalate(): void
    {
        foreach (['SET ROLE foodsy', 'SET ROLE agent_biz', 'SET ROLE agent_ctx', 'SET SESSION AUTHORIZATION foodsy', 'SET ROLE postgres'] as $sql) {
            try {
                $this->raw($sql, null, false);
                $this->fail("should not be allowed: {$sql}");
            } catch (\PDOException $e) {
                $this->assertContains($e->errorInfo[0], ['42501', '22023', '0LP01'], $sql.' '.$e->getMessage());
            }
        }
    }

    public function test_row_level_security_cannot_be_turned_off_from_the_session(): void
    {
        // the agent role has no BYPASSRLS: turning the setting off changes nothing, and for a role without the attribute "off" even raises an error
        $pdo = \Illuminate\Support\Facades\DB::connection('pgsql_agent')->getPdo();
        $pdo->exec('BEGIN READ ONLY');
        try {
            $pdo->exec('SET LOCAL row_security = off');
            $n = $pdo->query('SELECT count(*) AS n FROM agent.my_orders')->fetch(\PDO::FETCH_ASSOC);
            $this->assertSame('0', (string) $n['n']);
        } catch (\PDOException $e) {
            $this->assertContains($e->errorInfo[0], ['42501', '25P02']);
        } finally {
            $pdo->exec('ROLLBACK');
        }
    }

    public function test_a_statement_that_loops_is_stopped_by_the_timeout_or_the_cost_guard(): void
    {
        $this->expectException(SqlRejected::class);
        $this->ask('SELECT count(*) FROM generate_series(1, 100000000) a, generate_series(1, 100000000) b', $this->actor($this->userWithRole('admin')));
    }

    public function test_a_big_result_is_cut_and_marked(): void
    {
        $r = $this->ask('SELECT * FROM biz_orders', $this->actor($this->userWithRole('admin')));
        $this->assertLessThanOrEqual((int) config('agent.sql.max_rows.admin'), count($r->rows));
        $this->assertTrue($r->truncated);
    }

    public function test_every_statement_is_logged(): void
    {
        $before = DB::table('agent_query_logs')->count();
        $admin = $this->actor($this->userWithRole('admin'));
        $this->ask('SELECT 1', $admin);
        try {
            $this->ask('SELECT * FROM public.users', $admin);
        } catch (SqlRejected) {
        }
        $this->assertSame($before + 2, DB::table('agent_query_logs')->count());
        $last = DB::table('agent_query_logs')->orderByDesc('id')->first();
        $this->assertSame('rejected', $last->outcome);
        $this->assertSame('forbidden_object', $last->reject_reason);
    }
}
