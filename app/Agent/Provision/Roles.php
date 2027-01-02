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
    /** more connections than this mean a leak: the executor uses one per answer (config agent.quota.max_streams) */
    public const CONNECTION_LIMIT = 6;

    /** the databases of the cluster the agent has no reason to enter: nothing is provisioned there, so PUBLIC could still sleep and lock */
    public const SYSTEM_DATABASES = ['postgres', 'template1'];

    /** the settings of a session of the agent, per database: a restored or cloned database starts without them */
    public const SETTINGS = [
        'search_path' => 'agent, pg_catalog', 'default_transaction_read_only' => 'on', 'statement_timeout' => '5s',
        'lock_timeout' => '1s', 'idle_in_transaction_session_timeout' => '10s', 'work_mem' => '8MB', 'temp_file_limit' => '65536',
        'application_name' => 'foodsy-agent',
    ];

    /** the functions of pg_catalog with side effects or that can hold the server: nobody but the application calls them */
    private const DANGEROUS_FUNCTIONS = [
        'pg_notify', 'pg_terminate_backend', 'pg_cancel_backend', 'pg_reload_conf', 'pg_switch_wal', 'pg_create_restore_point',
        'pg_backup_start', 'pg_backup_stop', 'pg_export_snapshot', 'pg_stat_file', 'loread', 'lowrite', 'pg_drop_replication_slot',
    ];

    /** families, by name prefix: every variant and every signature, present and future */
    private const DANGEROUS_PREFIXES = [
        'pg_sleep', 'pg_advisory_', 'pg_try_advisory_', 'lo_', 'pg_logical_', 'pg_replication_slot', 'pg_create_logical_', 'pg_create_physical_',
        'pg_copy_logical_', 'pg_copy_physical_', 'pg_rotate_logfile', 'pg_read_', 'pg_ls_',
    ];

    /** SQL condition on pg_proc `p`: the one definition of "dangerous" shared by the provisioning and by Schema\Check */
    public static function dangerous(): string
    {
        $names = implode(', ', array_map(fn (string $n) => "'{$n}'", self::DANGEROUS_FUNCTIONS));
        $like = implode(' OR ', array_map(fn (string $p) => "p.proname LIKE '".str_replace('_', '\\_', $p)."%'", self::DANGEROUS_PREFIXES));

        return "(p.pronamespace = 'pg_catalog'::regnamespace AND (p.proname IN ({$names}) OR {$like}))";
    }

    /**
     * Roles are global to the cluster, but the settings and the privileges on pg_catalog belong to ONE database: run this in every database.
     *
     * @param  ?string  $agentPassword  null = leave the password of an existing role alone
     * @return list<string>
     */
    public static function statements(string $appRole, string $database, ?string $agentPassword): array
    {
        $q = fn (string $v) => "'".str_replace("'", "''", $v)."'";
        $id = fn (string $v) => '"'.str_replace('"', '""', $v).'"';
        $login = (string) config('agent.roles.login');
        $domain = [config('agent.roles.public'), config('agent.roles.own'), config('agent.roles.business'), config('agent.roles.ctx')];

        $attributes = 'NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS NOINHERIT CONNECTION LIMIT '.self::CONNECTION_LIMIT;
        $with = $agentPassword === null ? '' : " PASSWORD {$q($agentPassword)}";

        $out = [];
        $out[] = "DO \$do\$ BEGIN IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = {$q($login)}) THEN "
            ."CREATE ROLE {$id($login)} LOGIN{$with} {$attributes}; END IF; END \$do\$";
        $out[] = "ALTER ROLE {$id($login)} WITH LOGIN{$with} {$attributes}";
        foreach ($domain as $role) {
            $out[] = "DO \$do\$ BEGIN IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = {$q($role)}) THEN "
                ."CREATE ROLE {$id($role)} NOLOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE NOREPLICATION NOBYPASSRLS NOINHERIT; END IF; END \$do\$";
            // the application builds the views of each role (SET ROLE in the migration): a member that does not inherit its privileges
            $out[] = "GRANT {$id($role)} TO {$id($appRole)} WITH INHERIT FALSE, SET TRUE";
        }

        // the connection role: read-only by default, short timeouts; it is a member of nothing and owns nothing
        $out[] = "GRANT CONNECT, TEMPORARY ON DATABASE {$id($database)} TO {$id($login)}";
        foreach (self::SETTINGS as $name => $value) {
            // search_path is a list of identifiers: quoted as one string it would name a single schema called "agent, pg_catalog"
            $out[] = "ALTER ROLE {$id($login)} IN DATABASE {$id($database)} SET {$name} = ".($name === 'search_path' ? $value : $q($value));
        }
        // nobody else gets temporary tables by default
        $out[] = "REVOKE TEMPORARY ON DATABASE {$id($database)} FROM PUBLIC";
        $out[] = "GRANT TEMPORARY ON DATABASE {$id($database)} TO {$id($appRole)}";

        // the system databases: PUBLIC may connect to them by default. Who could and is not the agent keeps the privilege, explicitly
        $system = implode(', ', array_map($q, self::SYSTEM_DATABASES));
        $out[] = "DO \$do\$ DECLARE d record; r record; BEGIN FOR d IN SELECT datname FROM pg_database WHERE datname IN ({$system}) AND datname <> {$q($database)} LOOP "
            ."FOR r IN SELECT rolname FROM pg_roles WHERE rolcanlogin AND NOT rolsuper AND rolname <> {$q($login)} AND has_database_privilege('public', d.datname, 'CONNECT') LOOP "
            ."EXECUTE format('GRANT CONNECT ON DATABASE %I TO %I', d.datname, r.rolname); END LOOP; "
            ."EXECUTE format('REVOKE CONNECT ON DATABASE %I FROM PUBLIC, %I', d.datname, {$q($login)}); END LOOP; END \$do\$";

        // functions with effects the agent must never reach: revoked from everybody. The application gets back what PUBLIC had; what
        // PostgreSQL itself keeps from PUBLIC (pg_init_privs: lo_import, lo_export, pg_read_file...) it must not have: those read and write
        // files of the server, and an earlier version of this loop granted them
        $closed = implode(', ', array_map($id, [$login, ...$domain]));
        $out[] = "DO \$do\$ DECLARE f record; BEGIN FOR f IN SELECT p.oid::regprocedure AS sig, EXISTS (SELECT 1 FROM pg_init_privs i WHERE i.objoid = p.oid "
            ."AND i.classoid = 'pg_proc'::regclass AND NOT EXISTS (SELECT 1 FROM aclexplode(i.initprivs) a WHERE a.grantee = 0)) AS reserved "
            .'FROM pg_proc p WHERE '.self::dangerous().' LOOP '
            ."EXECUTE format('REVOKE EXECUTE ON FUNCTION %s FROM PUBLIC, {$closed}', f.sig); "
            ."IF NOT f.reserved THEN EXECUTE format('GRANT EXECUTE ON FUNCTION %s TO %I', f.sig, {$q($appRole)}); "
            ."ELSIF NOT (SELECT rolsuper FROM pg_roles WHERE rolname = {$q($appRole)}) THEN EXECUTE format('REVOKE EXECUTE ON FUNCTION %s FROM %I', f.sig, {$q($appRole)}); "
            .'END IF; END LOOP; END $do$';

        // REVOKE by a role that may not revoke is only a warning: the result is verified, so an incomplete provisioning fails
        $out[] = "DO \$do\$ DECLARE bad text; BEGIN SELECT string_agg(p.oid::regprocedure::text, ', ') INTO bad FROM pg_proc p WHERE ".self::dangerous()
            ." AND has_function_privilege({$q($login)}, p.oid, 'EXECUTE'); IF bad IS NOT NULL THEN RAISE EXCEPTION '% can still execute: % (run the provisioning as a superuser)', {$q($login)}, bad; END IF; "
            ."SELECT string_agg(datname, ', ') INTO bad FROM pg_database WHERE datname IN ({$system}) AND datname <> {$q($database)} AND has_database_privilege({$q($login)}, oid, 'CONNECT'); "
            ."IF bad IS NOT NULL THEN RAISE EXCEPTION '% can still connect to: % (run the provisioning as a superuser)', {$q($login)}, bad; END IF; END \$do\$";

        return $out;
    }
}
