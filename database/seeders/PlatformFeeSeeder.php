<?php

namespace Database\Seeders;

use App\PlatformFeeSetting;
use App\PlatformFeeTier;
use Illuminate\Database\Seeder;

// First-run defaults of the platform fees. Idempotent and never overwrites the admin's work: the settings row is
// created only if missing (model "legacy" = the 25% flat commission, no constraints) and the example brackets are
// written only together with it, so brackets the admin deleted never come back.
class PlatformFeeSeeder extends Seeder
{
    public function run(): void
    {
        if (PlatformFeeSetting::query()->exists()) {
            return;
        }
        PlatformFeeSetting::create(['model' => PlatformFeeSetting::LEGACY]);

        // example brackets, inactive until the admin chooses another model
        $examples = [
            PlatformFeeTier::FIXED => [[0, 15, 1.50], [15, 30, 1.00], [30, 60, 0.75], [60, null, 0.50]],
            PlatformFeeTier::PROGRESSIVE => [[0, 3000, 0.15], [3000, 8000, 0.20], [8000, null, 0.25]],
        ];
        foreach ($examples as $kind => $brackets) {
            foreach ($brackets as $i => [$from, $to, $value]) {
                $tier = new PlatformFeeTier(['kind' => $kind, 'from_amount' => $from, 'to_amount' => $to, 'value' => $value, 'sort' => $i]);
                $tier->save();
            }
        }
    }
}
