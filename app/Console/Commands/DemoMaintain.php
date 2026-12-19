<?php

namespace App\Console\Commands;

use App\Analytics\Archive;
use App\Demo\DatabaseSize;
use App\Demo\DemoGuard;
use App\Demo\DemoLock;
use App\Demo\Invariants;
use App\Demo\MonthlyStats;
use App\Demo\Pruning;
use App\Demo\RunLog;
use App\Demo\Timeline;
use Illuminate\Console\Command;

// Upkeep of the demo (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §9.8, §9.12–§9.14), in a fixed order, each step
// idempotent:
//   0. visitor cleanup (only with DEMO_INSTANCE=true and DEMO_VISITOR_CLEANUP=true, §9.14): first, so that the
//      aggregates of the open months are recomputed without the deleted rows
//   1. monthly aggregates of the closed months not frozen yet, recomputed from the detail (upsert, never added up)
//   2. the months leaving the retention window (demo_data.retention_months) verified against the detail again;
//      a month that still differs after one rewrite stops the freezing there (run failed)
//   3. verified months frozen (final, read by the analytics instead of the detail)
//   4. demo detail of the frozen months pruned (App\Demo\Pruning), within demo_data.max_run_seconds
//   5. ANALYZE, size of the database (demo_state size_history), invariants
// Steps 2–5 but the invariants are the weekly part ("prune" in the run log): this command always runs them,
// foodsy:cron only when demo_data.maintenance_every_days have passed. Demo campaigns (step 22) join later.
// --dry-run writes nothing (not even the run record) and reports what would happen. Exit 1 when the
// verification or an invariant fails.
class DemoMaintain extends Command
{
    protected $signature = 'foodsy:demo:maintain {--dry-run : only report, write nothing}';

    protected $description = 'Upkeep of the demo data: monthly aggregates, freezing, pruning beyond the retention, size, invariants';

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

        try {
            return self::perform($this, $dryRun, true, microtime(true) + (int) config('demo_data.max_run_seconds')) ? self::SUCCESS : self::FAILURE;
        } finally {
            if (! $dryRun) {
                DemoLock::release($owner);
            }
        }
    }

    /**
     * the upkeep itself, printed and recorded; the caller holds the lock (also used by foodsy:cron).
     * $weekly = also freeze, prune, ANALYZE and measure the size (steps 2–5).
     */
    public static function perform(Command $command, bool $dryRun, bool $weekly, float $deadline): bool
    {
        $started = microtime(true);
        $errors = [];
        $weeklyErrors = [];
        $counts = [];
        try {
            // 0. visitors (a stop on a limit fails the run but the upkeep goes on)
            if (DemoGuard::allows(DemoGuard::VISITORS)) {
                if (! DemoVisitors::cleanup($command, $dryRun)) {
                    $errors[] = 'visitor cleanup stopped';
                }
            } else {
                $command->line('  visitors    skipped: '.DemoGuard::denial(DemoGuard::VISITORS));
            }

            $now = now();
            $frozen = MonthlyStats::frozenMonths();
            $open = array_values(array_diff(MonthlyStats::closedMonths($now), $frozen));

            // 1. aggregates of the closed open months
            $fresh = MonthlyStats::compute($open);
            $counts['months_aggregated'] = count($open);
            if (! $dryRun) {
                $counts['rows_written'] = MonthlyStats::write($fresh, $open);
            }
            $command->line(sprintf('  aggregates  %d closed months (%d already frozen), %d rows', count($open), count($frozen), count($fresh)));

            if ($weekly) {
                $weeklyErrors = self::weekly($command, $dryRun, $open, $deadline, $counts);
                $errors = [...$errors, ...$weeklyErrors];
            } else {
                $command->line('  pruning     not due (every '.config('demo_data.maintenance_every_days').' days)');
            }

            $results = Invariants::check();
            foreach ($results as $name => $r) {
                $command->line(sprintf('  %s %-18s %s', $r['ok'] ? 'ok  ' : 'FAIL', $name, $r['detail']));
            }
            $failing = Invariants::failing($results);
            $counts['invariants_failing'] = count($failing);
            if ($failing) {
                $errors[] = 'invariants: '.implode(', ', $failing);
            }
            if (! $dryRun) {
                $seconds = microtime(true) - $started;
                if ($weekly) {
                    RunLog::record('prune', $weeklyErrors === [], $seconds, array_intersect_key($counts,
                        array_flip(['months_frozen', 'pruned_orders', 'pruned_lines', 'pruned_reviews', 'db_mb'])), $weeklyErrors ? implode('; ', $weeklyErrors) : null);
                }
                RunLog::record('maintain', $errors === [], $seconds, $counts, $errors ? implode('; ', $errors) : null);
            }
            $errors ? $command->error(implode('; ', $errors).'.') : $command->info('Demo maintained'.($dryRun ? ' (dry run, nothing written)' : '').'.');

            return $errors === [];
        } catch (\Throwable $e) {
            if (! $dryRun) {
                RunLog::record('maintain', false, microtime(true) - $started, $counts, $e->getMessage());
            }
            throw $e;
        }
    }

    /** steps 2–5 without the invariants: verify, freeze, prune, ANALYZE, size. Returns the errors. */
    private static function weekly(Command $command, bool $dryRun, array $open, float $deadline, array &$counts): array
    {
        $errors = [];
        $limit = MonthlyStats::key(Timeline::retentionStart(now()));
        $leaving = array_values(array_filter($open, fn ($m) => $m < $limit));

        // 2–3. verify and freeze the months leaving the window, in order: a failing month stops the freezing
        $toFreeze = $leaving;
        if ($leaving && ! $dryRun) {
            $bad = MonthlyStats::mismatches($leaving);
            if ($bad) {
                MonthlyStats::write(MonthlyStats::compute($bad), $bad);
                $bad = MonthlyStats::mismatches($bad);
            }
            if ($bad) {
                $toFreeze = array_values(array_filter($leaving, fn ($m) => $m < $bad[0]));
                $errors[] = 'aggregates differ from the detail after a rewrite: '.implode(', ', $bad);
            }
            MonthlyStats::freeze($toFreeze);
            Archive::forget();
        }
        $counts['months_frozen'] = count($toFreeze);
        $command->line(sprintf('  freeze      %d months before %s%s', count($toFreeze), $limit, $toFreeze ? ' ('.$toFreeze[0].' … '.end($toFreeze).')' : ''));

        // 4. pruning of the frozen months (a dry run counts what the already frozen months still hold)
        $pruned = Pruning::run($deadline, $dryRun);
        $counts += ['pruned_orders' => $pruned['orders'], 'pruned_lines' => $pruned['lines'], 'pruned_reviews' => $pruned['reviews']];
        $command->line(sprintf('  pruning     %d months, %d orders, %d lines, %d reviews%s', $pruned['months'], $pruned['orders'],
            $pruned['lines'], $pruned['reviews'], $pruned['finished'] ? '' : ' (time limit: continues next run)'));

        // 4a. the orders of the other restaurants only keep the last days
        $others = Pruning::others($deadline, $dryRun);
        $counts['pruned_orders'] += $others['orders'];
        $counts['pruned_lines'] += $others['lines'];
        $counts['pruned_reviews'] += $others['reviews'];
        $command->line(sprintf('  others      %d orders, %d lines, %d reviews outside the %d-day window%s', $others['orders'], $others['lines'],
            $others['reviews'], config('demo_data.others_keep_days', 100), $others['finished'] ? '' : ' (time limit: continues next run)'));
        $pruned['orders'] += $others['orders'];

        // 4b. results of the campaigns kept as aggregates; the ended ones with no use left in detail are removed
        [$campaignRows, $campaignsRemoved] = \App\Demo\Campaigns::archive(\Carbon\CarbonImmutable::now(), $dryRun);
        $counts['campaigns_archived'] = $campaignRows;
        $command->line(sprintf('  campaigns   %d results kept, %d ended removed', $campaignRows, $campaignsRemoved));

        // 5. statistics of the planner and size
        if (! $dryRun) {
            if ($pruned['orders'] > 0) {
                DatabaseSize::analyze();
            }
            $size = DatabaseSize::measure();
            DatabaseSize::record($size);
            [$sizeErrors, $sizeWarnings] = DatabaseSize::problems($size);
            $errors = [...$errors, ...$sizeErrors];
            $counts['db_mb'] = $size['total_mb'];
            $command->line("  size        {$size['total_mb']} MB");
            foreach ($sizeWarnings as $warning) {
                $command->warn("  {$warning}");
            }
        }

        return $errors;
    }
}
