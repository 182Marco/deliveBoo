<?php

namespace App\Console\Commands\Agent;

use App\Agent\Provision\Keys;
use App\Agent\Provision\Roles;
use App\Agent\Schema\Check;
use App\Agent\Schema\SchemaBuilder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

// Installs (or rebuilds) the database side of the AI agent: roles when the application role may create them, the schema `agent`
// and the secrets. Safe to repeat. In production run deploy/scripts/pg_agent_roles.sh first, then migrate.
// Exit code 1 when the perimeter (Schema\Check) is not sound at the end.
class AgentInstall extends Command
{
    protected $signature = 'foodsy:agent:install {--skip-roles : the roles already exist}';

    protected $description = 'Create the roles (if allowed), the schema agent and the secrets of the AI agent';

    public function handle(): int
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->warn('The AI agent needs PostgreSQL.');

            return self::FAILURE;
        }
        if (! $this->option('skip-roles')) {
            $me = DB::selectOne('SELECT current_user AS name, rolsuper AS can FROM pg_roles WHERE rolname = current_user');
            if ($me->can) {
                foreach (Roles::statements($me->name, DB::getDatabaseName(), (string) config('database.connections.pgsql_agent.password')) as $sql) {
                    DB::unprepared($sql);
                }
                $this->info('Roles ready.');
            } else {
                $this->warn('The application role is not a superuser and cannot protect the roles: run deploy/scripts/pg_agent_roles.sh (or use --skip-roles if they exist).');
            }
        }
        $this->info(SchemaBuilder::apply().' schema steps applied.');
        Keys::install();
        $this->info('Secrets registered.');
        // installed is not the same as sound: the roles may have been skipped, or belong to another database of the cluster
        if ($problems = Check::run()) {
            foreach ($problems as $line) {
                $this->error($line);
            }

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
