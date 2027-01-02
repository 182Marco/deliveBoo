<?php

namespace App\Agent\Schema;

use App\Agent\Provision\Roles;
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

        $p = self::protections($connection);
        if (! $db->selectOne('SELECT 1 AS x FROM pg_roles WHERE rolname = ?', [$agent])) {
            return $p;
        }

        // ---- no privilege on any relation outside the schema agent, in any schema (PUBLIC included: has_*_privilege is the effective answer)
        $relations = $db->select("SELECT n.nspname || '.' || c.relname AS name FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE c.relkind IN ('r', 'v', 'm', 'p', 'f', 'S') "
            ."AND n.nspname NOT IN ('agent', 'information_schema') AND n.nspname !~ '^pg_' "
            ."AND (has_any_column_privilege(?, c.oid, 'SELECT,INSERT,UPDATE,REFERENCES') OR has_table_privilege(?, c.oid, 'INSERT,UPDATE,DELETE,TRUNCATE,TRIGGER')) ORDER BY 1", [$agent, $agent]);
        foreach ($relations as $t) {
            $p[] = "{$agent} has a privilege on {$t->name}";
        }
        foreach ($db->select("SELECT nspname FROM pg_namespace WHERE nspname !~ '^pg_(toast|temp)' AND has_schema_privilege(?, oid, 'CREATE')", [$agent]) as $n) {
            $p[] = "{$agent} can create in schema {$n->nspname}";
        }
        if ($db->selectOne("SELECT has_schema_privilege(?, 'agent_private', 'USAGE') AS u", [$agent])->u) {
            $p[] = "{$agent} can use schema agent_private";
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

        foreach (Manifest::policies() as $table => $byRole) {
            foreach (array_keys($byRole) as $key) {
                if (! $db->selectOne("SELECT 1 AS x FROM pg_policies WHERE schemaname = 'public' AND tablename = ? AND policyname = ? AND roles = ?::name[]", [$table, 'agent_'.$key, '{'.$roles[$key].'}'])) {
                    $p[] = "policy agent_{$key} on {$table} is missing";
                }
            }
        }
        // permissive policies add up: one that is not in the manifest would widen what the domain roles see
        $extra = $db->select('SELECT tablename, policyname FROM pg_policies WHERE schemaname = \'public\' AND roles && ?::name[]', ['{public,'.implode(',', $domain).'}']);
        foreach ($extra as $e) {
            if (! isset(Manifest::policies()[$e->tablename][substr($e->policyname, 6)]) || ! str_starts_with($e->policyname, 'agent_')) {
                $p[] = "policy {$e->policyname} on {$e->tablename} is not in the manifest";
            }
        }

        // ---- the domain roles
        foreach ($domain as $role) {
            $row = $db->selectOne('SELECT rolsuper, rolbypassrls, rolcanlogin, rolcreaterole, rolcreatedb, rolreplication FROM pg_roles WHERE rolname = ?', [$role]);
            if (! $row) {
                $p[] = "role {$role} does not exist";

                continue;
            }
            if ($row->rolsuper || $row->rolbypassrls || $row->rolcanlogin || $row->rolcreaterole || $row->rolcreatedb || $row->rolreplication) {
                $p[] = "{$role} has a dangerous attribute (superuser, bypassrls, login, createrole, createdb or replication)";
            }
            if ($db->selectOne('SELECT 1 AS x FROM pg_auth_members WHERE member = ?::regrole', [$role])) {
                $p[] = "{$role} is a member of a role";
            }
            if ($db->selectOne("SELECT 1 AS x FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND pg_get_userbyid(c.relowner) = ?", [$role])) {
                $p[] = "{$role} owns a table in public (it would bypass row-level security)";
            }
        }

        // ---- functions of the schema: owned by a domain role, closed to PUBLIC, the SECURITY DEFINER ones with a fixed search_path
        foreach ($db->select("SELECT p.proname, p.prosecdef, p.proconfig::text AS config, pg_get_userbyid(p.proowner) AS owner, has_function_privilege('public', p.oid, 'EXECUTE') AS pub FROM pg_proc p WHERE p.pronamespace = 'agent'::regnamespace") as $f) {
            if (! in_array($f->owner, $domain, true)) {
                $p[] = "agent.{$f->proname} is owned by {$f->owner}, not by a role of the agent";
            }
            if ($f->prosecdef && ! str_contains((string) $f->config, 'search_path=pg_catalog')) {
                $p[] = "agent.{$f->proname} is SECURITY DEFINER without a fixed search_path";
            }
            if ($f->pub) {
                $p[] = "agent.{$f->proname} is executable by PUBLIC";
            }
        }
        foreach ($db->select("SELECT p.oid::regprocedure::text AS sig FROM pg_proc p WHERE p.prosecdef AND p.pronamespace <> 'agent'::regnamespace AND has_function_privilege(?, p.oid, 'EXECUTE')", [$agent]) as $f) {
            $p[] = "{$agent} can execute {$f->sig}, a SECURITY DEFINER function outside the schema agent";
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

    /**
     * The part of the perimeter only a superuser can set up (Provision\Roles): the login role, its settings, the functions of pg_catalog and the
     * databases it can enter. The migration that needs it refuses to go on when it returns something.
     *
     * @return list<string>
     */
    public static function protections(?string $connection = null): array
    {
        $db = DB::connection($connection);
        $agent = (string) config('agent.roles.login');
        $p = [];

        // ---- the login role: no attribute, no membership, owns nothing
        $r = $db->selectOne('SELECT oid, rolsuper, rolcreatedb, rolcreaterole, rolreplication, rolbypassrls, rolinherit, rolcanlogin, rolconnlimit FROM pg_roles WHERE rolname = ?', [$agent]);
        if (! $r) {
            return ["role {$agent} does not exist"];
        }
        foreach (['rolsuper', 'rolcreatedb', 'rolcreaterole', 'rolreplication', 'rolbypassrls', 'rolinherit'] as $flag) {
            if ($r->{$flag}) {
                $p[] = "{$agent} has {$flag}";
            }
        }
        if (! $r->rolcanlogin) {
            $p[] = "{$agent} cannot log in";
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

        // ---- the settings of its sessions in THIS database
        $set = [];
        foreach ($db->select('SELECT unnest(setconfig) AS line FROM pg_db_role_setting WHERE setrole = ? AND setdatabase = (SELECT oid FROM pg_database WHERE datname = current_database())', [$r->oid]) as $row) {
            [$name, $value] = explode('=', $row->line, 2);
            $set[$name] = $value;
        }
        foreach (Roles::SETTINGS as $name => $value) {
            if ($name !== 'application_name' && ($set[$name] ?? null) !== $value) {
                $p[] = "{$agent} has {$name} = ".($set[$name] ?? 'the server default')." in this database, not {$value}";
            }
        }
        // temp_file_limit is the one limit a session cannot lift by itself, unless the privilege to set it was granted
        if ($db->selectOne("SELECT has_parameter_privilege(?, 'temp_file_limit', 'SET') AS s", [$agent])->s) {
            $p[] = "{$agent} can change temp_file_limit";
        }

        // ---- the databases
        if (! $db->selectOne("SELECT has_database_privilege(?, current_database(), 'CONNECT') AS c", [$agent])->c) {
            $p[] = "{$agent} cannot connect to this database";
        }
        if ($db->selectOne("SELECT has_database_privilege(?, current_database(), 'CREATE') AS c", [$agent])->c) {
            $p[] = "{$agent} can create schemas";
        }
        foreach ($db->select("SELECT datname FROM pg_database WHERE datname = ANY (?::name[]) AND datname <> current_database() AND has_database_privilege(?, oid, 'CONNECT')", ['{'.implode(',', Roles::SYSTEM_DATABASES).'}', $agent]) as $d) {
            $p[] = "{$agent} can connect to the database {$d->datname}";
        }

        // ---- the dangerous functions, every variant: the same definition the provisioning revokes, privileges of PUBLIC included
        foreach ($db->select('SELECT p.oid::regprocedure::text AS sig FROM pg_proc p WHERE '.Roles::dangerous()." AND has_function_privilege(?, p.oid, 'EXECUTE') ORDER BY 1", [$agent]) as $f) {
            $p[] = "{$agent} can execute {$f->sig}";
        }

        return $p;
    }

    /**
     * What a real session of the agent gets, on its own connection: who it is, its limits, and that without an identity no row of a reserved view
     * comes out. The catalog says how it is meant to be; this says how it is.
     *
     * @return list<string>
     */
    public static function session(string $connection = 'pgsql_agent'): array
    {
        $pdo = DB::connection($connection)->getPdo();
        // the executor does the same after every statement: what is left is what the role itself imposes
        $pdo->exec('DISCARD ALL');
        $agent = (string) config('agent.roles.login');
        $p = [];
        $s = $pdo->query("SELECT session_user AS who, current_setting('default_transaction_read_only') AS ro, current_setting('statement_timeout') AS st, current_setting('temp_file_limit') AS tmp")->fetch(\PDO::FETCH_OBJ);
        if ($s->who !== $agent) {
            $p[] = "the agent connects as {$s->who}, not {$agent}";
        }
        if ($s->ro !== 'on' || $s->st === '0' || $s->tmp === '-1') {
            $p[] = "a session of {$agent} has default_transaction_read_only={$s->ro}, statement_timeout={$s->st}, temp_file_limit={$s->tmp}";
        }
        foreach (Manifest::views() as $name => $view) {
            if ($view['level'] !== 'public' && $pdo->query("SELECT EXISTS (SELECT 1 FROM agent.{$name}) AS leak")->fetchColumn()) {
                $p[] = "agent.{$name} shows rows to a session without an identity";
            }
        }

        return $p;
    }
}
