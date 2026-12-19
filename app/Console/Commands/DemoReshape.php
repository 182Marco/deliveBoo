<?php

namespace App\Console\Commands;

use App\Demo\DemoGuard;
use App\Demo\DemoLock;
use App\Demo\Reshape;
use Illuminate\Console\Command;

// One-off: brings an installed demo to the current shape of the data (App\Demo\Reshape). Dry run unless --apply; take a backup first.
class DemoReshape extends Command
{
    protected $signature = 'foodsy:demo:reshape {--apply : write (without it only report)}';

    protected $description = 'Reshape an installed demo: four restaurants for the demo owner, a busier demo customer, the others only keep the last days';

    public function handle(): int
    {
        if ($reason = DemoGuard::denial(DemoGuard::REFRESH)) {
            $this->error($reason);

            return self::FAILURE;
        }
        $apply = (bool) $this->option('apply');
        $owner = 'reshape:'.gethostname().':'.getmypid();
        if ($apply && ! DemoLock::acquire($owner)) {
            $this->warn('Another demo job holds the lock: nothing done.');

            return self::SUCCESS;
        }
        try {
            $out = Reshape::run($apply);
        } finally {
            if ($apply) {
                DemoLock::release($owner);
            }
        }
        foreach ($out as $key => $value) {
            $this->line(sprintf('  %-24s %s', $key, is_array($value) ? implode(', ', $value) : $value));
        }
        $this->info($apply ? 'Demo reshaped. Run foodsy:demo:refresh to write the days since the install.' : 'Dry run: nothing written. Use --apply.');

        return self::SUCCESS;
    }
}
