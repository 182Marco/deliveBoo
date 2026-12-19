<?php

namespace App\Agent\Schema;

use Illuminate\Support\Facades\DB;

/**
 * Builds the schema `agent` of the AI agent from the Manifest (migration 2026_12_19_000000 and `foodsy:agent:schema`).
 * Runs as the application role (owner of the tables, NOT a superuser in production); the objects that must belong to a domain role are
 * created, and have their privileges granted and revoked, under SET LOCAL ROLE: only the owner of a view or a function can change who may use it,
 * and the application role may switch because the roles were granted to it (Provision\Roles). ProvisioningTest runs all this with the
 * privileges of production.
 * Idempotent: the schema `agent` is dropped and rebuilt, the secrets in `agent_private` stay.
 */
final class SchemaBuilder
{
    /** @return list<array{role: ?string, sql: string}> */
    public static function steps(): array
    {
        $r = Manifest::roles();
        $login = (string) config('agent.roles.login');
        $steps = [];
        $as = function (?string $role, string $sql) use (&$steps) {
            $steps[] = ['role' => $role, 'sql' => $sql];
        };

        // ---- 1. schemas, extension, keys (application role). The keys table is in `public`, not in agent_private: Laravel and the demo/copy tools
        // list the tables of EVERY schema by bare name, so a table in another schema breaks them (found by the full suite on PostgreSQL).
        $as(null, 'CREATE SCHEMA IF NOT EXISTS agent_private');
        $as(null, 'REVOKE ALL ON SCHEMA agent_private FROM PUBLIC');
        $as(null, 'CREATE EXTENSION IF NOT EXISTS pgcrypto WITH SCHEMA agent_private');
        $as(null, 'CREATE TABLE IF NOT EXISTS public.agent_keys (purpose text NOT NULL, secret text NOT NULL, active boolean NOT NULL DEFAULT true, created_at timestamptz NOT NULL DEFAULT now(), PRIMARY KEY (purpose, secret))');
        $as(null, 'REVOKE ALL ON public.agent_keys FROM PUBLIC');
        $as(null, "GRANT USAGE ON SCHEMA agent_private TO {$r['ctx']}");
        $as(null, "GRANT SELECT ON public.agent_keys TO {$r['ctx']}");
        $as(null, 'DROP SCHEMA IF EXISTS agent CASCADE');
        $as(null, 'CREATE SCHEMA agent');
        $as(null, 'REVOKE ALL ON SCHEMA agent FROM PUBLIC');
        $as(null, "GRANT USAGE ON SCHEMA agent TO {$login}");
        foreach ($r as $role) {
            $as(null, "GRANT USAGE, CREATE ON SCHEMA agent TO {$role}");
        }

        // ---- 2. functions (the policies call them)
        foreach (self::functions() as $f) {
            // created, closed and opened by the same role: only the owner of an object can change who may use it, and the application
            // role (which is not a superuser in production) owns neither the functions nor the views of a domain role
            $owner = $f['owner'] ? $r[$f['owner']] : null;
            $as($owner, $f['sql']);
            $as($owner, "REVOKE ALL ON FUNCTION {$f['signature']} FROM PUBLIC");
            foreach ($f['execute'] as $who) {
                $as($owner, "GRANT EXECUTE ON FUNCTION {$f['signature']} TO ".($who === 'login' ? $login : $r[$who]));
            }
        }

        // ---- 3. privileges and row-level security on the base tables
        foreach (Manifest::grants() as $table => $byRole) {
            foreach (Manifest::roles() as $key => $role) {
                $as(null, "REVOKE ALL ON public.{$table} FROM {$role}");
            }
            $as(null, "REVOKE ALL ON public.{$table} FROM {$login}");
            foreach ($byRole as $key => $columns) {
                $as(null, "GRANT SELECT (".implode(', ', array_map(fn ($c) => '"'.$c.'"', $columns)).") ON public.{$table} TO {$r[$key]}");
            }
            $as(null, "ALTER TABLE public.{$table} ENABLE ROW LEVEL SECURITY");
        }
        foreach (Manifest::policies() as $table => $byRole) {
            foreach ($byRole as $key => $using) {
                $name = 'agent_'.$key;
                $as(null, "DROP POLICY IF EXISTS {$name} ON public.{$table}");
                $as(null, "CREATE POLICY {$name} ON public.{$table} AS PERMISSIVE FOR SELECT TO {$r[$key]} USING ({$using})");
            }
        }

        // ---- 4. views, each owned by its domain role
        foreach (Manifest::views() as $name => $view) {
            $as($r[$view['owner']], "CREATE VIEW agent.{$name} AS {$view['sql']}");
            $as($r[$view['owner']], "GRANT SELECT ON agent.{$name} TO {$login}");
        }

        // ---- 5. the domain roles stop being able to create anything in the schema
        foreach ($r as $role) {
            $as(null, "REVOKE CREATE ON SCHEMA agent FROM {$role}");
        }

        return $steps;
    }

    // EXECUTE is checked against the user who RUNS the statement (foodsy_agent), not against the owner of a view or the table of a policy:
    // so the login role needs it on every function a view or a policy calls. SqlGuard keeps the model from calling them directly.
    /** @return list<array{owner: ?string, signature: string, execute: list<string>, sql: string}> */
    private static function functions(): array
    {
        $tz = \App\Restaurant::TIMEZONE;

        return [
            // identity: verifies the signed context (HMAC, expiry), then that the account exists and is not banned
            ['owner' => 'ctx', 'signature' => 'agent.uid()', 'execute' => ['pub', 'own', 'biz', 'login'], 'sql' => <<<'SQL'
CREATE FUNCTION agent.uid() RETURNS bigint LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = pg_catalog AS $fn$
DECLARE raw text; parts text[]; k record; signed boolean := false; account bigint;
BEGIN
  raw := nullif(current_setting('foodsy.ctx', true), '');
  IF raw IS NULL THEN RETURN NULL; END IF;
  parts := string_to_array(raw, '.');
  IF array_length(parts, 1) IS DISTINCT FROM 4 OR parts[1] <> 'v1' THEN RETURN NULL; END IF;
  IF parts[2] !~ '^[0-9]{1,18}$' OR parts[3] !~ '^[0-9]{1,12}$' OR parts[4] !~ '^[0-9a-f]{64}$' THEN RETURN NULL; END IF;
  IF parts[3]::bigint < extract(epoch FROM statement_timestamp())::bigint THEN RETURN NULL; END IF;
  FOR k IN SELECT secret FROM public.agent_keys WHERE purpose = 'ctx' AND active LOOP
    IF encode(agent_private.hmac('v1.' || parts[2] || '.' || parts[3], k.secret, 'sha256'), 'hex') = parts[4] THEN signed := true; EXIT; END IF;
  END LOOP;
  IF NOT signed THEN RETURN NULL; END IF;
  account := parts[2]::bigint;
  PERFORM 1 FROM public.users u WHERE u.id = account AND u.banned_at IS NULL;
  IF NOT FOUND THEN RETURN NULL; END IF;
  RETURN account;
END
$fn$
SQL],
            ['owner' => 'ctx', 'signature' => 'agent.is_admin()', 'execute' => ['pub', 'own', 'biz', 'login'], 'sql' => <<<'SQL'
CREATE FUNCTION agent.is_admin() RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog AS $fn$
  SELECT EXISTS (SELECT 1 FROM public.users u WHERE u.id = agent.uid() AND u.role = 'admin' AND u.banned_at IS NULL)
$fn$
SQL],
            // the restaurants of a restaurateur (role and ban are checked every time: an account that lost its role loses them)
            ['owner' => 'ctx', 'signature' => 'agent.my_restaurants()', 'execute' => ['pub', 'own', 'biz', 'login'], 'sql' => <<<'SQL'
CREATE FUNCTION agent.my_restaurants() RETURNS bigint[] LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog AS $fn$
  SELECT coalesce(array_agg(r.id), ARRAY[]::bigint[]) FROM public.restaurants r JOIN public.users u ON u.id = r.user_id
  WHERE u.id = agent.uid() AND u.role = 'restaurateur' AND u.banned_at IS NULL
$fn$
SQL],
            // pseudonym of a customer, stable per restaurateur: the agent can count distinct and returning customers, never identify one
            ['owner' => 'ctx', 'signature' => 'agent.customer_ref(text, bigint)', 'execute' => ['biz', 'login'], 'sql' => <<<'SQL'
CREATE FUNCTION agent.customer_ref(email text, owner_id bigint) RETURNS text LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog AS $fn$
  SELECT CASE WHEN email IS NULL THEN NULL ELSE left(encode(agent_private.hmac(lower(email) || ':' || coalesce(owner_id, 0)::text,
    (SELECT k.secret FROM public.agent_keys k WHERE k.purpose = 'salt' AND k.active ORDER BY k.created_at LIMIT 1), 'sha256'), 'hex'), 20) END
$fn$
SQL],
            // twins of rules written in PHP: see App\Agent\Schema\Rules (every one has an exhaustive parity test)
            ['owner' => 'pub', 'signature' => 'agent.season_ok(integer, integer, integer)', 'execute' => ['pub', 'login'], 'sql' => <<<'SQL'
CREATE FUNCTION agent.season_ok(from_month integer, to_month integer, month integer) RETURNS boolean LANGUAGE sql IMMUTABLE AS $fn$
  SELECT from_month IS NULL OR to_month IS NULL
    OR CASE WHEN from_month <= to_month THEN month >= from_month AND month <= to_month ELSE month >= from_month OR month <= to_month END
$fn$
SQL],
            ['owner' => 'pub', 'signature' => 'agent.open_at(bigint, timestamptz)', 'execute' => ['pub', 'login'], 'sql' => <<<SQL
CREATE FUNCTION agent.open_at(rid bigint, at timestamptz) RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog AS \$fn\$
  SELECT CASE WHEN NOT EXISTS (SELECT 1 FROM public.opening_hours h WHERE h.restaurant_id = rid) THEN true ELSE EXISTS (
    SELECT 1 FROM public.opening_hours h CROSS JOIN LATERAL (SELECT (at AT TIME ZONE '{$tz}') AS lt) l
    WHERE h.restaurant_id = rid AND (
      (h.weekday = extract(isodow FROM l.lt)::int - 1 AND h.opens_at <= l.lt::time AND (h.closes_at > l.lt::time OR h.closes_at <= h.opens_at))
      OR (h.weekday = (extract(isodow FROM l.lt)::int + 5) % 7 AND h.closes_at <= h.opens_at AND h.closes_at > l.lt::time))) END
\$fn\$
SQL],
            ['owner' => 'biz', 'signature' => 'agent.promotion_state(text, timestamp, timestamp, integer, integer, numeric, numeric, timestamp)', 'execute' => ['biz', 'login'], 'sql' => <<<'SQL'
CREATE FUNCTION agent.promotion_state(status text, starts_at timestamp, ends_at timestamp, max_redemptions integer, redemptions_count integer,
  budget numeric, discount_total numeric, at timestamp) RETURNS text LANGUAGE sql IMMUTABLE AS $fn$
  SELECT CASE WHEN status <> 'active' THEN status
    WHEN starts_at IS NOT NULL AND at < starts_at THEN 'scheduled'
    WHEN ends_at IS NOT NULL AND at >= ends_at THEN 'expired'
    WHEN (max_redemptions IS NOT NULL AND redemptions_count >= max_redemptions) OR (budget IS NOT NULL AND discount_total >= budget) THEN 'exhausted'
    ELSE 'live' END
$fn$
SQL],
        ];
    }

    /** runs the steps; $connection = the application connection (never the agent's) */
    public static function apply(?string $connection = null): int
    {
        $db = DB::connection($connection);
        $count = 0;
        $db->transaction(function () use ($db, &$count) {
            foreach (self::steps() as $step) {
                if ($step['role']) {
                    $db->unprepared("SET LOCAL ROLE {$step['role']}");
                }
                $db->unprepared($step['sql']);
                if ($step['role']) {
                    $db->unprepared('RESET ROLE');
                }
                $count++;
            }
        });

        return $count;
    }
}
