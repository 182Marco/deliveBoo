<?php

namespace App\Agent\Provision;

/**
 * The PostgreSQL roles of the AI agent (.claude/plans/PIANO_ASSISTENTE_AI.md, D.1) as a list of SQL statements.
 * Roles belong to the whole cluster, not to a database, and the application role cannot create them in production:
 * deploy/scripts/pg_agent_roles.sh pipes `php artisan foodsy:agent:roles --sql` into psql as the superuser; in development
 * and in CI (where the application role is a superuser) `foodsy:agent:install` runs the same statements itself.
 * Every statement is idempotent.
 */
final class Roles
{
    /** the functions of pg_catalog with side effects or that can hold the server: nobody but the application calls them */
    private const DANGEROUS_FUNCTIONS = [
        'pg_sleep', 'pg_sleep_for', 'pg_sleep_until', 'pg_notify', 'pg_terminate_backend', 'pg_cancel_backend',
        'pg_reload_conf', 'pg_rotate_logfile', 'pg_switch_wal', 'pg_create_restore_point', 'pg_backup_start', 'pg_backup_stop',
    ];

    /** families, by name prefix */
    private const DANGEROUS_PREFIXES = ['pg_advisory_', 'pg_try_advisory_', 'lo_', 'pg_logical_', 'pg_replication_slot'];

    /** @return list<string> */
    public static function statements(string $appRole, string $database, string $agentPassword): array
    {
        $q = fn (string $v) => "'".str_replace("'", "''", $v)."'";
        $id = fn (string $v) => '"'.str_replace('"', '""', $v).'"';
        $login = (string) config('agent.roles.login');
        $domain = [config('agent.roles.public'), config('agent.roles.own'), config('agent.roles.business'), config('agent.roles.ctx')];

        $out = [];
        $out[] = "DO \$do\$ BEGIN IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = {$q($login)}) THEN "
            ."CREATE ROLE {$id($login)} LOGIN PASSWORD {$q($agentPassword)} NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS NOINHERIT CONNECTION LIMIT 6; END IF; END \$do\$";
        $out[] = "ALTER ROLE {$id($login)} WITH LOGIN PASSWORD {$q($agentPassword)} NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS NOINHERIT CONNECTION LIMIT 6";
        foreach ($domain as $role) {
            $out[] = "DO \$do\$ BEGIN IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = {$q($role)}) THEN "
                ."CREATE ROLE {$id($role)} NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS NOINHERIT; END IF; END \$do\$";
            // the application builds the views of each role (SET ROLE in the migration): a member that does not inherit its privileges
            $out[] = "GRANT {$id($role)} TO {$id($appRole)} WITH INHERIT FALSE, SET TRUE";
        }

        // the connection role: read-only by default, short timeouts; it is a member of nothing and owns nothing
        $out[] = "GRANT CONNECT, TEMPORARY ON DATABASE {$id($database)} TO {$id($login)}";
        $settings = [
            'search_path' => 'agent, pg_catalog', 'default_transaction_read_only' => 'on', 'statement_timeout' => '5s',
            'lock_timeout' => '1s', 'idle_in_transaction_session_timeout' => '10s', 'work_mem' => '8MB', 'temp_file_limit' => '65536',
            'application_name' => 'foodsy-agent',
        ];
        foreach ($settings as $name => $value) {
            // search_path is a list of identifiers: quoted as one string it would name a single schema called "agent, pg_catalog"
            $out[] = "ALTER ROLE {$id($login)} IN DATABASE {$id($database)} SET {$name} = ".($name === 'search_path' ? $value : $q($value));
        }
        // nobody else gets temporary tables by default
        $out[] = "REVOKE TEMPORARY ON DATABASE {$id($database)} FROM PUBLIC";
        $out[] = "GRANT TEMPORARY ON DATABASE {$id($database)} TO {$id($appRole)}";

        // functions with effects the agent must never reach: revoked from everybody, given back to the application
        $names = implode(', ', array_map($q, self::DANGEROUS_FUNCTIONS));
        $like = implode(' OR ', array_map(fn (string $p) => 'p.proname LIKE '.$q(str_replace('_', '\\_', $p).'%'), self::DANGEROUS_PREFIXES));
        $out[] = "DO \$do\$ DECLARE f record; BEGIN FOR f IN SELECT p.oid::regprocedure AS sig FROM pg_proc p "
            ."WHERE p.pronamespace = 'pg_catalog'::regnamespace AND (p.proname IN ({$names}) OR {$like}) LOOP "
            ."EXECUTE format('REVOKE EXECUTE ON FUNCTION %s FROM PUBLIC', f.sig); "
            ."EXECUTE format('GRANT EXECUTE ON FUNCTION %s TO %I', f.sig, {$q($appRole)}); END LOOP; END \$do\$";

        return $out;
    }
}
