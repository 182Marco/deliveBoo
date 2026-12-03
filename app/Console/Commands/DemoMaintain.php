<?php

namespace App\Console\Commands;

use App\Demo\DemoGuard;
use App\Demo\DemoLock;
use App\Demo\Invariants;
use App\Demo\RunLog;
use Illuminate\Console\Command;

// Daily upkeep of the demo (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §9.8, §9.12). Today: the invariants of what the demo
// must always show (App\Demo\Invariants). Grows with the next steps: monthly aggregates and pruning beyond
// 36 months (step 7), cleanup of the visitors' data (step 8), demo campaigns (step 22). --dry-run writes
// nothing (not even the run record). Exit 1 when an invariant fails.
class DemoMaintain extends Command
{
    protected $signature = 'foodsy:demo:maintain {--dry-run : only report, write nothing}';

    protected $description = 'Daily upkeep of the demo data: invariants (aggregates, pruning and cleanup in later steps)';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if ($reason = DemoGuard::denial(DemoGuard::REFRESH)) {
            $this->error($reason);

            return self::FAILURE;
        }
        $owner = 'maintain:'.gethostname().':'.getmypid();
        if (! $dryRun && ! DemoLock::acquire($owner)) {
            $this->warn('Another demo job holds the lock: nothing done.');

            return self::SUCCESS;
        }

        $started = microtime(true);
        try {
            $results = Invariants::check();
            foreach ($results as $name => $r) {
                $this->line(sprintf('  %s %-18s %s', $r['ok'] ? 'ok  ' : 'FAIL', $name, $r['detail']));
            }
            $failing = Invariants::failing($results);
            if (! $dryRun) {
                RunLog::record('maintain', $failing === [], microtime(true) - $started, ['invariants_failing' => count($failing)],
                    $failing ? 'invariants: '.implode(', ', $failing) : null);
            }
            $failing ? $this->error('Invariants failing: '.implode(', ', $failing).'.') : $this->info('Demo maintained: every invariant holds.');

            return $failing ? self::FAILURE : self::SUCCESS;
        } finally {
            if (! $dryRun) {
                DemoLock::release($owner);
            }
        }
    }
}
