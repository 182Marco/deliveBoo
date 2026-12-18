<?php

use App\Agent\Provision\Keys;
use App\Agent\Provision\Roles;
use App\Agent\Schema\Manifest;
use App\Agent\Schema\SchemaBuilder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// The database side of the AI agent (.claude/plans/PIANO_ASSISTENTE_AI.md, Phase 1): schema `agent` with the views the agent can
// read, row-level security on the tables behind them, the functions that verify the signed identity. Built from
// App\Agent\Schema\Manifest. PostgreSQL only (a no-op elsewhere, like the citext migration).
// The roles must exist first: in production deploy/scripts/pg_agent_roles.sh creates them (the application role cannot);
// where the application role may create roles (development, CI) this migration does it.
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $wanted = [config('agent.roles.login'), ...array_values(Manifest::roles())];
        $present = collect(DB::select('SELECT rolname FROM pg_roles WHERE rolname IN ('.implode(',', array_fill(0, count($wanted), '?')).')', $wanted))->pluck('rolname')->all();
        if (array_diff($wanted, $present)) {
            $me = DB::selectOne('SELECT current_user AS name, rolsuper OR rolcreaterole AS can FROM pg_roles WHERE rolname = current_user');
            if (! $me->can) {
                throw new RuntimeException('The PostgreSQL roles of the AI agent are missing ('.implode(', ', array_diff($wanted, $present))
                    .'). Create them first: deploy/scripts/pg_agent_roles.sh (production) or `php artisan foodsy:agent:install` as a superuser.');
            }
            foreach (Roles::statements($me->name, DB::getDatabaseName(), (string) config('database.connections.pgsql_agent.password')) as $sql) {
                DB::unprepared($sql);
            }
        }

        SchemaBuilder::apply();
        if (config('agent.ctx_secret')) {
            Keys::install();
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        DB::unprepared('DROP SCHEMA IF EXISTS agent CASCADE');
        foreach (array_keys(Manifest::policies()) as $table) {
            foreach (Manifest::policies()[$table] as $key => $using) {
                DB::unprepared("DROP POLICY IF EXISTS agent_{$key} ON public.{$table}");
            }
            DB::unprepared("ALTER TABLE public.{$table} DISABLE ROW LEVEL SECURITY");
        }
    }
};
