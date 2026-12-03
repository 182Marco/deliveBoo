<?php

namespace App\Console\Commands;

use App\Cart;
use App\Demo\DemoGuard;
use App\Demo\DemoLock;
use App\Demo\RunLog;
use App\Demo\Timeline;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

// The one command of the daily schedule (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §9.8): GitHub Actions on the
// public demo, by hand in development (§9.18). It runs the tasks that are due, comparing the last successful runs
// saved in demo_state with today (days of Zurich, so a late or early run changes nothing):
//   generation of the missing days   every demo_data.generate_every_days (1)
//   upkeep: visitors, aggregates, invariants, abandoned carts           every run
//   freezing, pruning, ANALYZE, size every demo_data.maintenance_every_days (7)
// Database unreachable → retries after demo_data.cron_retry_seconds, then exit 1 touching nothing. Not an installed
// demo, migrations pending (deploy in progress) or switched off → nothing to do, exit 0: the cron never installs.
// Exception: switched off on the public demo (production + DEMO_INSTANCE=true) → exit 1.
// Lock busy → exit 0. A failed task → exit 1 (red job, email from GitHub). Counts and durations only (public logs).
class DemoCron extends Command
{
    protected $signature = 'foodsy:cron {--all : run every task now, due or not}';

    protected $description = 'Daily job of the demo data: run the generation and upkeep tasks that are due';

    public function handle(): int
    {
        if (! $this->connect()) {
            return self::FAILURE;
        }
        // on the public demo a switched-off generation is a misconfiguration, not a reason to rest: a red job (and the
        // email from GitHub) instead of a green run that writes nothing every day
        if (app()->isProduction() && config('demo_data.instance') && ! config('demo_data.refresh')) {
            $this->error('Demo data is switched off on the public demo instance (DEMO_DATA_REFRESH=false): nothing done.');

            return self::FAILURE;
        }
        if ($reason = DemoGuard::denial(DemoGuard::REFRESH)) {
            $this->warn("Nothing to do: {$reason}");

            return self::SUCCESS;
        }
        $owner = 'cron:'.gethostname().':'.getmypid();
        if (! DemoLock::acquire($owner)) {
            $this->warn('Another demo job holds the lock: nothing done, the next run catches up.');

            return self::SUCCESS;
        }

        $started = microtime(true);
        $deadline = $started + (int) config('demo_data.max_run_seconds');
        try {
            $due = $this->option('all') ? ['refresh' => true, 'prune' => true] : self::due(now());
            $this->line('Due: '.implode(', ', [...array_keys(array_filter($due)), 'daily upkeep']).'.');
            $ok = true;
            if ($due['refresh']) {
                $ok = DemoRefresh::generate($this, $deadline) && $ok;
            }
            // guest carts left alone (App\Cart::prunable), the same job as the Laravel scheduler's
            $this->call('model:prune', ['--model' => [Cart::class]]);
            $ok = DemoMaintain::perform($this, false, $due['prune'], $deadline) && $ok;
            RunLog::record('cron', $ok, microtime(true) - $started, array_map('intval', $due));
            $ok ? $this->info(sprintf('Cron done in %.1f s.', microtime(true) - $started)) : $this->error('Cron finished with errors (see above).');

            return $ok ? self::SUCCESS : self::FAILURE;
        } finally {
            DemoLock::release($owner);
        }
    }

    /**
     * which periodic tasks are due at $now: a task is due when its last successful run is at least N days of
     * Zurich old (or never ran). The daily upkeep is always due.
     *
     * @return array{refresh: bool, prune: bool}
     */
    public static function due(CarbonInterface $now): array
    {
        $daysSince = function (string $task) use ($now): ?int {
            $last = RunLog::last($task)['last_ok'] ?? null;

            return $last === null ? null : (int) Timeline::date(\Carbon\Carbon::parse($last))->diffInDays(Timeline::date($now), true);
        };
        $isDue = fn (string $task, int $every) => ($days = $daysSince($task)) === null || $days >= max(1, $every);

        return [
            'refresh' => $isDue('refresh', (int) config('demo_data.generate_every_days')),
            'prune' => $isDue('prune', (int) config('demo_data.maintenance_every_days')),
        ];
    }

    /** reach the database, retrying after each wait of demo_data.cron_retry_seconds */
    private function connect(): bool
    {
        $waits = (array) config('demo_data.cron_retry_seconds');
        for ($attempt = 0; ; $attempt++) {
            try {
                DB::connection()->getPdo();

                return true;
            } catch (\Throwable $e) {
                if ($attempt >= count($waits)) {
                    $this->error('Database unreachable after '.($attempt + 1).' attempts ('.$e::class.'): nothing done.');

                    return false;
                }
                $this->warn('Database unreachable, retrying in '.$waits[$attempt].' s.');
                sleep((int) $waits[$attempt]);
                DB::purge();
            }
        }
    }
}
