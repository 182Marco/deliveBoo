<?php

namespace App\Agent\Schema;

use Illuminate\Support\Facades\DB;

/**
 * The perimeter of the AI agent, read from the real PostgreSQL catalog (never from the migration that was meant to build it).
 * `foodsy:agent:check` runs it (health check, CI, after every deploy) and the agent switches itself off when it finds anything.
 * Every line it returns is a way for the agent to see or do more than it should.
 */
final class Check
{
    /** column names that must never appear in a view (customer contact data, credentials, payment data, internal keys) */
    public const PII = '/(email|phone|password|token|secret|(^|_)vat($|_)|google|transaction|remember|demo_key|customer_(name|lastname|address|phone)|avatar|iban|card)/i';

    /** @return list<string> the problems found (empty = healthy) */
    public static function run(?string $connection = null): array
    {
        $db = DB::connection($connection);
        $p = [];
        if (! $db->selectOne("SELECT 1 AS x FROM pg_namespace WHERE nspname IN ('agent', 'agent_private') HAVING count(*) = 2")) {
            return ['the schemas agent and agent_private do not exist: run the migrations'];
        }
        $agent = (string) config('agent.roles.login');
        $roles = Manifest::roles();
        $domain = [$roles['pub'], $roles['own'], $roles['biz'], $roles['ctx']];

        // ---- the login role
        $r = $db->selectOne('SELECT oid, rolsuper, rolcreatedb, rolcreaterole, rolreplication, rolbypassrls, rolinherit, rolcanlogin, rolconnlimit FROM pg_roles WHERE rolname = ?', [$agent]);
        if (! $r) {
            return ["role {$agent} does not exist"];
        }
        foreach (['rolsuper', 'rolcreatedb', 'rolcreaterole', 'rolreplication', 'rolbypassrls', 'rolinherit'] as $flag) {
            if ($r->{$flag}) {
                $p[] = "{$agent} has {$flag}";
            }
        }
        if ($r->rolconnlimit < 1 || $r->rolconnlimit > 10) {
            $p[] = "{$agent} has no sensible connection limit ({$r->rolconnlimit})";
        }
        if ($db->selectOne('SELECT 1 AS x FROM pg_auth_members WHERE member = ? OR roleid = ?', [$r->oid, $r->oid])) {
            $p[] = "{$agent} is a member of a role (or has members)";
        }
        foreach ([['pg_class', 'relowner'], ['pg_proc', 'proowner'], ['pg_namespace', 'nspowner'], ['pg_type', 'typowner'], ['pg_database', 'datdba']] as [$table, $col]) {
            if ($db->selectOne("SELECT 1 AS x FROM {$table} WHERE {$col} = ?", [$r->oid])) {
                $p[] = "{$agent} owns objects ({$table})";
            }
        }

        // ---- no privilege on any table outside the schema agent
        $tables = $db->select("SELECT n.nspname || '.' || c.relname AS name FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE c.relkind IN ('r', 'v', 'm', 'p', 'f', 'S') AND n.nspname IN ('public', 'agent_private')");
        foreach ($tables as $t) {
            $row = $db->selectOne("SELECT has_any_column_privilege(?, ?::regclass, 'SELECT,INSERT,UPDATE,REFERENCES') AS any, "
                ."has_table_privilege(?, ?::regclass, 'INSERT,UPDATE,DELETE,TRUNCATE,TRIGGER') AS write", [$agent, $t->name, $agent, $t->name]);
            if ($row->any || $row->write) {
                $p[] = "{$agent} has a privilege on {$t->name}";
            }
        }
        foreach (['public', 'agent', 'agent_private'] as $schema) {
            if ($db->selectOne('SELECT has_schema_privilege(?, ?, \'CREATE\') AS c', [$agent, $schema])->c) {
                $p[] = "{$agent} can create in schema {$schema}";
            }
        }
        if ($db->selectOne("SELECT has_schema_privilege(?, 'agent_private', 'USAGE') AS u", [$agent])->u) {
            $p[] = "{$agent} can use schema agent_private";
        }
        if ($db->selectOne('SELECT has_database_privilege(?, current_database(), \'CREATE\') AS c', [$agent])->c) {
            $p[] = "{$agent} can create schemas";
        }

        // ---- the views: exactly the manifest, owned by a domain role, readable only by the login role, no sensitive column
        $views = $db->select("SELECT c.relname, pg_get_userbyid(c.relowner) AS owner, c.relacl::text AS acl, c.reloptions FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'agent' AND c.relkind IN ('v', 'r', 'm')");
        $found = [];
        foreach ($views as $v) {
            $found[$v->relname] = $v;
            $ownerKey = Manifest::views()[$v->relname]['owner'] ?? null;
            if ($ownerKey === null) {
                $p[] = "agent.{$v->relname} is not in the manifest";

                continue;
            }
            if ($v->owner !== $roles[$ownerKey]) {
                $p[] = "agent.{$v->relname} is owned by {$v->owner}, not {$roles[$ownerKey]}";
            }
            if (! $db->selectOne('SELECT has_table_privilege(?, ?::regclass, \'SELECT\') AS s', [$agent, "agent.{$v->relname}"])->s) {
                $p[] = "{$agent} cannot read agent.{$v->relname}";
            }
            if ($db->selectOne("SELECT has_table_privilege(?, ?::regclass, 'INSERT,UPDATE,DELETE,TRUNCATE') AS w", [$agent, "agent.{$v->relname}"])->w) {
                $p[] = "{$agent} can write agent.{$v->relname}";
            }
            if (str_contains((string) $v->acl, '=r/') && preg_match('/(^|[{,])=r\//', (string) $v->acl)) {
                $p[] = "agent.{$v->relname} is readable by PUBLIC";
            }
            foreach ($db->select('SELECT attname FROM pg_attribute WHERE attrelid = ?::regclass AND attnum > 0 AND NOT attisdropped', ["agent.{$v->relname}"]) as $col) {
                if (preg_match(self::PII, $col->attname)) {
                    $p[] = "agent.{$v->relname}.{$col->attname} looks like personal or secret data";
                }
            }
        }
        foreach (array_diff(Manifest::viewNames(), array_keys($found)) as $missing) {
            $p[] = "agent.{$missing} is in the manifest but missing";
        }

        // ---- row-level security on every table the domain roles read, policies only for domain roles
        foreach (array_keys(Manifest::grants()) as $table) {
            $row = $db->selectOne('SELECT relrowsecurity FROM pg_class WHERE oid = ?::regclass', ["public.{$table}"]);
            if (! $row || ! $row->relrowsecurity) {
                $p[] = "public.{$table} has no row-level security";
            }
        }
        $bad = $db->select("SELECT c.relname, pol.polname FROM pg_policy pol JOIN pg_class c ON c.oid = pol.polrelid WHERE pol.polname LIKE 'agent\\_%' AND (0 = ANY (pol.polroles) OR pol.polcmd <> 'r')");
        foreach ($bad as $b) {
            $p[] = "policy {$b->polname} on {$b->relname} applies to PUBLIC or to more than SELECT";
        }

        // ---- the domain roles
        foreach ($domain as $role) {
            $row = $db->selectOne('SELECT rolsuper, rolbypassrls, rolcanlogin, rolcreaterole, rolcreatedb FROM pg_roles WHERE rolname = ?', [$role]);
            if (! $row) {
                $p[] = "role {$role} does not exist";

                continue;
            }
            if ($row->rolsuper || $row->rolbypassrls || $row->rolcanlogin || $row->rolcreaterole || $row->rolcreatedb) {
                $p[] = "{$role} has a dangerous attribute (superuser, bypassrls, login, createrole or createdb)";
            }
            if ($db->selectOne("SELECT 1 AS x FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND pg_get_userbyid(c.relowner) = ?", [$role])) {
                $p[] = "{$role} owns a table in public (it would bypass row-level security)";
            }
        }

        // ---- functions: executable only where meant, the SECURITY DEFINER ones with a fixed search_path
        foreach ($db->select("SELECT p.proname, p.prosecdef, p.proconfig::text AS config, pg_get_userbyid(p.proowner) AS owner FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'agent'") as $f) {
            if ($f->prosecdef && ! str_contains((string) $f->config, 'search_path=pg_catalog')) {
                $p[] = "agent.{$f->proname} is SECURITY DEFINER without a fixed search_path";
            }
            if ($db->selectOne("SELECT has_function_privilege('public', p.oid, 'EXECUTE') AS e FROM pg_proc p WHERE p.oid = ?::regproc", ["agent.{$f->proname}"]) ?->e) {
                $p[] = "agent.{$f->proname} is executable by PUBLIC";
            }
        }
        foreach (['pg_sleep', 'pg_sleep_for', 'pg_advisory_lock', 'pg_try_advisory_lock', 'pg_terminate_backend', 'pg_cancel_backend', 'pg_notify', 'lo_import', 'lo_export', 'pg_read_file', 'pg_ls_dir', 'pg_logical_emit_message'] as $name) {
            foreach ($db->select("SELECT p.oid::regprocedure::text AS sig, has_function_privilege(?, p.oid, 'EXECUTE') AS e FROM pg_proc p WHERE p.proname = ? AND p.pronamespace = 'pg_catalog'::regnamespace", [$agent, $name]) as $f) {
                if ($f->e) {
                    $p[] = "{$agent} can execute {$f->sig}";
                }
            }
        }
        $keys = $db->selectOne("SELECT count(*) AS n FROM public.agent_keys WHERE purpose = 'ctx' AND active");
        if ((int) $keys->n < 1) {
            $p[] = 'no active context key in public.agent_keys';
        }
        if (! $db->selectOne("SELECT 1 AS x FROM public.agent_keys WHERE purpose = 'salt'")) {
            $p[] = 'no pseudonymisation salt in public.agent_keys';
        }

        return $p;
    }
}
