<?php

namespace App\Console\Commands\Agent;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

// Retention of what the AI assistant writes (config/agent.php `retention`): old conversations, audit rows and usage counters.
// Separate from foodsy:cron on purpose (the demo job is not touched); run daily by foodsy-agent-prune.timer on the server.
class AgentPrune extends Command
{
    protected $signature = 'foodsy:agent:prune {--dry-run : count what would go, delete nothing}';

    protected $description = 'Delete old AI assistant conversations, audit rows and usage counters (retention in config/agent.php)';

    public function handle(): int
    {
        $retention = config('agent.retention');
        $dry = (bool) $this->option('dry-run');
        $plan = [
            'conversations' => DB::table('agent_conversations')->where(fn ($q) => $q->where('last_message_at', '<', now()->subDays((int) $retention['messages']))
                ->orWhere(fn ($q2) => $q2->whereNull('last_message_at')->where('created_at', '<', now()->subDays((int) $retention['messages'])))),
            'query_logs_ok' => DB::table('agent_query_logs')->where('outcome', 'ok')->where('created_at', '<', now()->subDays((int) $retention['query_logs'])),
            'query_logs_rejected' => DB::table('agent_query_logs')->where('outcome', '!=', 'ok')->where('created_at', '<', now()->subDays((int) $retention['query_logs_rejected'])),
            'usage' => DB::table('agent_usage')->where('day', '<', now()->subDays((int) $retention['usage'])->format('Y-m-d')),
        ];
        foreach ($plan as $name => $query) {
            $count = $dry ? $query->count() : $query->delete();
            $this->line(($dry ? 'would delete ' : 'deleted ').$count.' '.$name);
        }

        return self::SUCCESS;
    }
}
