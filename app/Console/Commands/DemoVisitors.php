<?php

namespace App\Console\Commands;

use App\Demo\DemoGuard;
use App\Demo\DemoLock;
use App\Demo\RunLog;
use App\Demo\VisitorCleanup;
use Illuminate\Console\Command;

// Cleanup of what visitors of the public demo leave behind (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §9.14):
// App\Demo\VisitorCleanup. Also a step of foodsy:demo:maintain; this command runs it alone, by hand. Only on an
// installed demo instance (DEMO_INSTANCE=true) with DEMO_VISITOR_CLEANUP=true. --dry-run counts, writes nothing.
// Exit 1 when a limit or the preliminary check stops it (then nothing is deleted).
class DemoVisitors extends Command
{
    protected $signature = 'foodsy:demo:visitors {--dry-run : only count, delete nothing}';

    protected $description = 'Delete the accounts and rows of demo visitors inactive for more than 90 days';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if ($reason = DemoGuard::denial(DemoGuard::VISITORS)) {
            $this->error($reason);

            return self::FAILURE;
        }
        $owner = 'visitors:'.gethostname().':'.getmypid();
        if (! $dryRun && ! DemoLock::acquire($owner)) {
            $this->warn('Another demo job holds the lock: nothing done.');

            return self::SUCCESS;
        }

        try {
            return self::cleanup($this, $dryRun) ? self::SUCCESS : self::FAILURE;
        } finally {
            if (! $dryRun) {
                DemoLock::release($owner);
            }
        }
    }

    /** runs the cleanup, prints and records it (also called by foodsy:demo:maintain, which holds the lock) */
    public static function cleanup(Command $command, bool $dryRun): bool
    {
        $started = microtime(true);
        try {
            $counts = VisitorCleanup::run(now(), $dryRun);
        } catch (\RuntimeException $e) {
            $command->error($e->getMessage());
            if (! $dryRun) {
                RunLog::record('visitors', false, microtime(true) - $started, [], $e->getMessage());
            }

            return false;
        }
        $command->line('  visitors    '.implode(', ', array_map(fn ($t, $n) => "{$n} {$t}", array_keys($counts), $counts))
            .($dryRun ? ' (dry run: nothing deleted)' : ''));
        if (! $dryRun) {
            RunLog::record('visitors', true, microtime(true) - $started, $counts);
        }

        return true;
    }
}
