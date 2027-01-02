<?php

namespace App\Console\Commands\Agent;

use App\Agent\Health;
use App\Agent\Schema\Check;
use App\Agent\Sql\Actor;
use App\Agent\Sql\SqlExecutor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

// Health check of the AI agent's database perimeter (App\Agent\Schema\Check) plus a real session of the agent: its limits,
// no reserved row without an identity, one guest query. Exit code 1 = do not enable the agent.
class AgentCheck extends Command
{
    protected $signature = 'foodsy:agent:check';

    protected $description = 'Check the PostgreSQL perimeter of the AI agent (roles, privileges, row-level security, views)';

    public function handle(): int
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->warn('The AI agent needs PostgreSQL: nothing to check.');

            return self::FAILURE;
        }
        Health::forget();      // the assistant takes this verdict into account at its next request
        $problems = Check::run();
        if (! $problems) {
            try {
                $problems = Check::session();
                $r = (new SqlExecutor)->run('SELECT count(*) FROM restaurants', Actor::guest());
                $this->line("A guest query works ({$r->ms} ms).");
            } catch (\Throwable $e) {
                $problems[] = 'a guest query failed: '.$e->getMessage();
            }
        }
        foreach ($problems as $line) {
            $this->error($line);
        }
        if ($problems) {
            $this->error(count($problems).' problem(s): the AI agent must stay off.');

            return self::FAILURE;
        }
        $this->info('The perimeter of the AI agent is sound.');

        return self::SUCCESS;
    }
}
