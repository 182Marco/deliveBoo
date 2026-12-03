<?php

namespace App\Console\Commands;

use App\Demo\Adoption;
use App\Demo\DemoGuard;
use App\Demo\DemoLock;
use App\Demo\DemoState;
use App\Demo\Timeline;
use Illuminate\Console\Command;

// Turns an EXISTING database populated by the seeders (before demo_key existed) into a demo
// (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §9.15): sets the demo_key of the rows it recognises (App\Demo\Adoption)
// and writes the marker. Never deletes nor changes anything else; never in production. The install day
// must be given: it is the day the seeded history ends on (2026-11-23 for the development database).
class DemoAdopt extends Command
{
    protected $signature = 'foodsy:demo:adopt
        {--as-of= : day the seeded history ends on, YYYY-MM-DD (required)}
        {--epoch= : first day of the history; default computed from --as-of}
        {--profile= : seeding profile the database was built with; default SEED_PROFILE}
        {--dry-run : only count the rows that would be marked}';

    protected $description = 'Mark the seeded rows of an existing database as demo data (never in production)';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun && ($reason = DemoGuard::denial(DemoGuard::ADOPT))) {
            $this->error($reason);

            return self::FAILURE;
        }
        if ($dryRun && app()->environment('production')) {
            $this->error('Adopting an existing database is never allowed in production.');

            return self::FAILURE;
        }
        if (! $this->option('as-of')) {
            $this->error('Give --as-of: the day the seeded history ends on (e.g. --as-of=2026-11-23).');

            return self::FAILURE;
        }
        $profile = $this->option('profile') ?: config('seeding.profile');
        if (! is_array(config("seeding.profiles.{$profile}"))) {
            $this->error("Unknown seeding profile \"{$profile}\".");

            return self::FAILURE;
        }
        try {
            $timeline = $this->option('epoch')
                ? new Timeline($this->option('epoch'), $this->option('as-of'))
                : Timeline::forInstall($this->option('as-of'));
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $owner = 'adopt:'.gethostname().':'.getmypid();
        if (! $dryRun && ! DemoLock::acquire($owner)) {
            $this->error('Another demo job holds the lock: try again later.');

            return self::FAILURE;
        }
        try {
            $started = microtime(true);
            $counts = (new Adoption($timeline, $profile))->run($dryRun);
            $summary = collect($counts)->map(fn ($n, $table) => "{$n} {$table}")->implode(', ');
            if ($dryRun) {
                $this->info("Dry run, nothing written. Rows to mark: {$summary}.");

                return self::SUCCESS;
            }

            DemoState::put('install', $timeline->toArray() + [
                'status' => DemoGuard::INSTALLED,
                'mode' => 'adopt',
                'profile' => $profile,
                'installed_at' => now()->toIso8601String(),
                'adopted' => $counts,
            ]);
            $this->info(sprintf('Database adopted in %.1f s (epoch %s, as of %s). Rows marked: %s.',
                microtime(true) - $started, $timeline->epoch->toDateString(), $timeline->asOf->toDateString(), $summary));

            return self::SUCCESS;
        } finally {
            if (! $dryRun) {
                DemoLock::release($owner);
            }
        }
    }
}
