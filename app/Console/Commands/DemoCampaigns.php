<?php

namespace App\Console\Commands;

use App\Demo\Campaigns;
use App\Demo\DemoGuard;
use App\Demo\DemoLock;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

// The demo campaigns (App\Demo\Campaigns): writes the missing ones and prices the demo orders inside them with the real engine,
// or with --rollback puts every order back to its list price and removes campaigns and uses. Only rows with a demo_key. The
// daily refresh does the same, so this is for a database that already has history (after foodsy:demo:adopt) or to undo.
class DemoCampaigns extends Command
{
    protected $signature = 'foodsy:demo:campaigns {--rollback : undo the campaigns} {--dry-run : count only (rollback)}';

    protected $description = 'Write the demo campaigns and price the demo orders inside them (or undo it with --rollback)';

    public function handle(): int
    {
        if ($reason = DemoGuard::denial(DemoGuard::REFRESH)) {
            $this->error($reason);

            return self::FAILURE;
        }
        $owner = 'campaigns:'.gethostname().':'.getmypid();
        if (! DemoLock::acquire($owner)) {
            $this->warn('Another demo job holds the lock: nothing done.');

            return self::SUCCESS;
        }
        try {
            if ($this->option('rollback')) {
                $n = Campaigns::rollback((bool) $this->option('dry-run'));
                $this->info($this->option('dry-run') ? "{$n} orders would go back to their list price." : "{$n} orders back to their list price, campaigns removed.");

                return self::SUCCESS;
            }
            $counts = Campaigns::run(CarbonImmutable::now());
            $this->info("Campaigns written: {$counts['campaigns']}, orders priced: {$counts['priced']}.");

            return self::SUCCESS;
        } finally {
            DemoLock::release($owner);
        }
    }
}
