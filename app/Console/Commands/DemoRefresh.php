<?php

namespace App\Console\Commands;

use App\Demo\Continuation;
use App\Demo\DemoGuard;
use App\Demo\DemoLock;
use App\Demo\RunLog;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

// Writes the demo days missing up to now (App\Demo\Continuation): orders, new customers, reviews and replies
// that are due, orders moved forward to delivered, ratings of the places touched. Only on an installed demo
// (DemoGuard), under the shared lock: busy lock = exit 0 with a warning (the next run catches up).
// Stops after --max-days whole days or demo_data.max_run_seconds: the next run continues from the horizon.
// Prints counts and durations only (public logs).
class DemoRefresh extends Command
{
    protected $signature = 'foodsy:demo:refresh {--max-days= : whole days at most in this run (default demo_data.max_catchup_days)}';

    protected $description = 'Generate the demo days missing up to now (orders, customers, reviews, replies)';

    public function handle(): int
    {
        if ($reason = DemoGuard::denial(DemoGuard::REFRESH)) {
            $this->error($reason);

            return self::FAILURE;
        }
        $owner = 'refresh:'.gethostname().':'.getmypid();
        if (! DemoLock::acquire($owner)) {
            $this->warn('Another demo job holds the lock: nothing done, the next run catches up.');

            return self::SUCCESS;
        }

        $started = microtime(true);
        try {
            $counts = Continuation::forInstalled()->run(
                CarbonImmutable::now(),
                (int) ($this->option('max-days') ?: config('demo_data.max_catchup_days')),
                $started + (int) config('demo_data.max_run_seconds'),
            );
            RunLog::record('refresh', true, microtime(true) - $started, $counts);
            $this->info(sprintf('Demo refreshed in %.1f s: %s.', microtime(true) - $started,
                collect($counts)->map(fn ($n, $what) => "{$n} {$what}")->implode(', ')));

            return self::SUCCESS;
        } catch (\Throwable $e) {
            // the unit in progress was rolled back by its transaction; the horizon did not move
            RunLog::record('refresh', false, microtime(true) - $started, [], $e::class);
            $this->error('Refresh failed ('.$e::class.'): the next run retries from the same day.');
            report($e);

            return self::FAILURE;
        } finally {
            DemoLock::release($owner);
        }
    }
}
