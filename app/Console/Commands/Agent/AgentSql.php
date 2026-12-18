<?php

namespace App\Console\Commands\Agent;

use App\Agent\Sql\Actor;
use App\Agent\Sql\SqlExecutor;
use App\Agent\Sql\SqlRejected;
use App\User;
use Illuminate\Console\Command;

// Runs one statement through the same executor the agent uses, as a guest or as an account: to try the views and the row-level
// security by hand (`foodsy:agent:sql --as=user:12 "SELECT count(*) FROM my_orders"`). Not available in production.
class AgentSql extends Command
{
    protected $signature = 'foodsy:agent:sql {sql : the statement} {--as=guest : guest or user:<id>}';

    protected $description = 'Run a statement as the AI agent would, for a guest or an account (development tool)';

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('Not available in production.');

            return self::FAILURE;
        }
        $as = (string) $this->option('as');
        $actor = Actor::guest();
        if (str_starts_with($as, 'user:')) {
            $user = User::find((int) substr($as, 5));
            if (! $user) {
                $this->error('No such account.');

                return self::FAILURE;
            }
            $actor = Actor::forUser($user);
        }
        try {
            $result = (new SqlExecutor)->run((string) $this->argument('sql'), $actor);
        } catch (SqlRejected $e) {
            $this->error("[{$e->reason}] {$e->getMessage()}");

            return self::FAILURE;
        }
        $this->line(implode(' | ', array_column($result->columns, 'name')));
        foreach ($result->rows as $row) {
            $this->line(implode(' | ', array_map(fn ($v) => is_scalar($v) || $v === null ? (string) $v : json_encode($v), $row)));
        }
        $this->info(count($result->rows).' rows, '.$result->ms.' ms'.($result->truncated ? ' (truncated)' : '').", level {$actor->level}");

        return self::SUCCESS;
    }
}
