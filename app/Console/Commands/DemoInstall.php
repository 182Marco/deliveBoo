<?php

namespace App\Console\Commands;

use App\Demo\DemoGuard;
use App\Demo\DemoLock;
use App\Demo\DemoState;
use App\Demo\Timeline;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

// First population of a NEW demo database (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §9.15). Only explicit: the
// cron never installs. Allowed on an empty database (or to resume an interrupted install), refused on
// a database with data and no demo marker. Writes the marker "installing" with epoch and install day,
// runs the idempotent seeders, then marks it "installed". Run again on an installed demo: nothing to do.
// Prints only counts and durations (the logs of the public workflows are readable by anyone).
class DemoInstall extends Command
{
    protected $signature = 'foodsy:demo:install
        {--profile= : seeding profile (full, public, test); default SEED_PROFILE}
        {--as-of= : install day YYYY-MM-DD the history ends on (reproduces an install made the day after); default yesterday, the last complete day}';

    protected $description = 'Install the demo data on an empty database (explicit, idempotent, resumable)';

    public function handle(): int
    {
        if (DemoGuard::state() === DemoGuard::INSTALLED && config('demo_data.refresh')) {
            $this->info('The demo is already installed: nothing to do.');

            return self::SUCCESS;
        }
        if ($reason = DemoGuard::denial(DemoGuard::INSTALL)) {
            $this->error($reason);

            return self::FAILURE;
        }

        $marker = DemoState::install();
        $profile = $this->option('profile') ?: ($marker['profile'] ?? config('seeding.profile'));
        if (! is_array(config("seeding.profiles.{$profile}"))) {
            $this->error("Unknown seeding profile \"{$profile}\".");

            return self::FAILURE;
        }
        try {
            $timeline = $marker
                ? new Timeline($marker['epoch'], $marker['as_of'])
                : Timeline::forInstall($this->option('as-of') ?: null);
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        // an interrupted install resumes with its own profile and day, never with different ones
        if ($marker && (($this->option('profile') && $this->option('profile') !== $marker['profile'])
            || ($this->option('as-of') && $this->option('as-of') !== $marker['as_of']))) {
            $this->error("An install of profile {$marker['profile']} as of {$marker['as_of']} is in progress: resume it with the same options.");

            return self::FAILURE;
        }

        $owner = 'install:'.gethostname().':'.getmypid();
        if (! DemoLock::acquire($owner)) {
            $this->error('Another demo job holds the lock ('.(DemoLock::holder()['owner'] ?? '?').'): try again later.');

            return self::FAILURE;
        }

        try {
            $started = microtime(true);
            DemoState::put('install', $timeline->toArray() + [
                'status' => DemoGuard::INSTALLING,
                'mode' => 'install',
                'profile' => $profile,
                'started_at' => $marker['started_at'] ?? now()->toIso8601String(),
            ]);
            $this->line(($marker ? 'Resuming' : 'Installing')." the demo: profile {$profile}, as of {$timeline->asOf->toDateString()}, epoch {$timeline->epoch->toDateString()}.");

            // the seeders read the day from the marker (Database\Seeders\Support\SeedTime)
            config(['seeding.profile' => $profile]);
            $exit = Artisan::call('db:seed', ['--force' => true]);
            if ($exit !== 0) {
                $this->error('Seeding failed: run the command again to resume.');

                return self::FAILURE;
            }

            DemoState::put('install', ['status' => DemoGuard::INSTALLED, 'installed_at' => now()->toIso8601String()] + DemoState::install());
            $this->info(sprintf('Demo installed in %.1f s: %s.', microtime(true) - $started, self::counts()));

            return self::SUCCESS;
        } finally {
            DemoLock::release($owner);
        }
    }

    /** rows of the main tables, never their content */
    public static function counts(): string
    {
        return collect(['users', 'restaurants', 'plates', 'orders', 'reviews'])
            ->map(fn ($table) => \Illuminate\Support\Facades\DB::table($table)->count()." {$table}")
            ->implode(', ');
    }
}
