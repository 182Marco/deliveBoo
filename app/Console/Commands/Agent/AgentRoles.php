<?php

namespace App\Console\Commands\Agent;

use App\Agent\Provision\Roles;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

// The SQL that creates the PostgreSQL roles of the AI agent. Production: deploy/scripts/pg_agent_roles.sh pipes `--sql` into psql as the
// superuser (the application role cannot create roles). Development and CI, where the application role is a superuser: `foodsy:agent:install`.
class AgentRoles extends Command
{
    protected $signature = 'foodsy:agent:roles {--sql : print the statements instead of running them}';

    protected $description = 'Statements that create the PostgreSQL roles of the AI agent (idempotent)';

    public function handle(): int
    {
        $password = (string) config('database.connections.pgsql_agent.password');
        if ($password === '') {
            $this->error('DB_AGENT_PASSWORD is empty.');

            return self::FAILURE;
        }
        $statements = Roles::statements((string) config('database.connections.pgsql.username'), (string) config('database.connections.pgsql.database'), $password);
        if ($this->option('sql')) {
            foreach ($statements as $sql) {
                $this->line($sql.';');
            }

            return self::SUCCESS;
        }
        foreach ($statements as $sql) {
            DB::unprepared($sql);
        }
        $this->info(count($statements).' statements run.');

        return self::SUCCESS;
    }
}
