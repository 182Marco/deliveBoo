<?php

namespace App\Console\Commands;

use App\Demo\DemoLock;
use App\Demo\DemoState;
use Illuminate\Console\Command;

// The shared lock of the demo jobs from outside (§9.15): deploy.yml takes it before the migrations, waiting for a
// cron in progress, and releases it at the end (also after an error). Before the first migration there is no
// demo_state table yet: nothing can be running, acquire succeeds.
class DemoLockCommand extends Command
{
    protected $signature = 'foodsy:demo:lock {action : acquire, release or status}
        {--owner= : name of the holder, e.g. deploy-<run id>}
        {--wait=0 : seconds to wait for a busy lock}
        {--minutes=60 : the lock expires after this, if the holder dies}';

    protected $description = 'Take, release or show the shared lock of the demo jobs (deploy)';

    public function handle(): int
    {
        $action = (string) $this->argument('action');
        if (! in_array($action, ['acquire', 'release', 'status'], true)) {
            $this->error('Action must be acquire, release or status.');

            return self::FAILURE;
        }
        if (! DemoState::available()) {
            $this->info('No demo_state table yet (first deploy): nothing to lock.');

            return self::SUCCESS;
        }
        if ($action === 'status') {
            $holder = DemoLock::holder();
            $this->line($holder ? "Held by {$holder['owner']} until {$holder['expires_at']} UTC." : 'Free.');

            return self::SUCCESS;
        }
        $owner = (string) $this->option('owner');
        if ($owner === '') {
            $this->error('--owner is required.');

            return self::FAILURE;
        }
        if ($action === 'release') {
            $this->line(DemoLock::release($owner) ? 'Released.' : 'Not held by this owner: nothing to release.');

            return self::SUCCESS;
        }
        if (DemoLock::acquireWaiting($owner, (int) $this->option('wait'), (int) $this->option('minutes'))) {
            $this->info('Lock acquired.');

            return self::SUCCESS;
        }
        $this->error('The lock is still held by '.(DemoLock::holder()['owner'] ?? 'another job').'.');

        return self::FAILURE;
    }
}
