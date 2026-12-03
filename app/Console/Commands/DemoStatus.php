<?php

namespace App\Console\Commands;

use App\Demo\Continuation;
use App\Demo\DatabaseSize;
use App\Demo\DemoGuard;
use App\Demo\DemoLock;
use App\Demo\DemoState;
use App\Demo\Invariants;
use App\Demo\MonthlyStats;
use App\Demo\RunLog;
use App\Demo\Timeline;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

// The health of the demo data, read only (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §9.4): install, horizon, last runs,
// delay of the generation, invariants, monthly aggregates, size of the database. Exit 1 when something needs
// attention: not an installed demo, generation older than demo_data.stale_after_days, last run of a task failed,
// an invariant failing, database above demo_data.db_max_mb (last measure of maintain).
// Used by hand and as the last step of the daily workflow. Counts only, never rows.
class DemoStatus extends Command
{
    protected $signature = 'foodsy:demo:status {--json : machine-readable output}';

    protected $description = 'Health of the demo data: install, horizon, last runs, delays and invariants';

    public function handle(): int
    {
        $state = DemoGuard::state();
        $install = DemoState::available() ? DemoState::install() : null;
        $problems = [];
        $report = ['state' => $state, 'install' => $install ? array_intersect_key($install, array_flip(['status', 'mode', 'profile', 'epoch', 'as_of', 'installed_at'])) : null];

        if ($state !== DemoGuard::INSTALLED) {
            $problems[] = "not an installed demo ({$state})";
        } else {
            $horizon = DemoState::get(Continuation::HORIZON) ?? $install['as_of'];
            $refresh = RunLog::last('refresh');
            $lastOk = $refresh['last_ok'] ?? null;
            $age = $lastOk ? now()->diffInDays(\Carbon\Carbon::parse($lastOk), true) : null;
            $report += [
                'horizon' => $horizon,
                // the horizon is the last complete day: yesterday means up to date
                'days_behind' => max(0, (int) Timeline::date($horizon)->diffInDays(Timeline::date(now()), true) - 1),
                'last_runs' => collect(['cron', 'refresh', 'maintain', 'prune', 'visitors'])->mapWithKeys(fn ($t) => [$t => RunLog::last($t)])->all(),
                'lock' => DemoLock::holder(),
                'invariants' => Invariants::check(),
                'aggregates' => [
                    'frozen_until' => DB::table(MonthlyStats::TABLE)->where('status', MonthlyStats::FROZEN)->max('month'),
                    'open_months' => DB::table(MonthlyStats::TABLE)->where('status', MonthlyStats::OPEN)->distinct()->count('month'),
                    'retention_from' => MonthlyStats::key(Timeline::retentionStart(now())),
                ],
                'size' => DatabaseSize::last(),
            ];
            [$sizeErrors, $sizeWarnings] = DatabaseSize::problems($report['size']);
            $report['warnings'] = $sizeWarnings;
            $problems = [...$problems, ...$sizeErrors];
            if ($age === null || $age > (int) config('demo_data.stale_after_days')) {
                $problems[] = $age === null ? 'the generation never ran' : sprintf('last generation %.1f days ago', $age);
            }
            // the daily job, once it exists, must have succeeded in the last 36 hours (§11.2, L5)
            $cron = $report['last_runs']['cron']['last_ok'] ?? null;
            if ($report['last_runs']['cron'] && ($cron === null || now()->diffInHours(\Carbon\Carbon::parse($cron), true) > 36)) {
                $problems[] = $cron === null ? 'the daily job never succeeded' : sprintf('last successful daily job %.0f hours ago', now()->diffInHours(\Carbon\Carbon::parse($cron), true));
            }
            foreach ($report['last_runs'] as $task => $run) {
                if ($run && ! $run['ok']) {
                    $problems[] = "last {$task} failed";
                }
            }
            foreach (Invariants::failing($report['invariants']) as $name) {
                $problems[] = "invariant {$name}";
            }
        }
        $report['problems'] = $problems;

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->line("Demo: {$state}".($install ? " · profile {$install['profile']} · epoch {$install['epoch']} · installed as of {$install['as_of']}" : ''));
            if (isset($report['horizon'])) {
                $this->line("Complete days up to {$report['horizon']} (".($report['days_behind'] ? "{$report['days_behind']} days behind" : 'up to date').')');
                foreach ($report['last_runs'] as $task => $run) {
                    $this->line(sprintf('  %-9s %s', $task, $run ? ($run['ok'] ? 'ok' : 'FAILED')." at {$run['at']} ({$run['seconds']} s)" : 'never'));
                }
                foreach ($report['invariants'] as $name => $r) {
                    $this->line(sprintf('  %s %-18s %s', $r['ok'] ? 'ok  ' : 'FAIL', $name, $r['detail']));
                }
                $a = $report['aggregates'];
                $this->line(sprintf('Monthly aggregates: frozen up to %s, %d open months, detail kept from %s',
                    $a['frozen_until'] ?? 'none', $a['open_months'], $a['retention_from']));
                $this->line($report['size'] ? "Database {$report['size']['total_mb']} MB (measured {$report['size']['at']})" : 'Database size never measured');
                foreach ($report['warnings'] as $warning) {
                    $this->warn("  {$warning}");
                }
            }
            $problems ? $this->error('Attention: '.implode('; ', $problems).'.') : $this->info('Everything is fine.');
        }

        return $problems ? self::FAILURE : self::SUCCESS;
    }
}
