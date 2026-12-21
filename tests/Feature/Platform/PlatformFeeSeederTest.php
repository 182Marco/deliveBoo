<?php

namespace Tests\Feature\Platform;

use App\PlatformFeeSetting;
use App\PlatformFeeTier;
use Database\Seeders\PlatformFeeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlatformFeeSeederTest extends TestCase
{
    use RefreshDatabase;

    public function testSeedsLegacyModelAndNeverOverwritesTheAdminsWork()
    {
        // the shared test database already ran the seeder once
        $this->assertSame(PlatformFeeSetting::LEGACY, PlatformFeeSetting::firstOrFail()->model);
        $this->assertSame(1, PlatformFeeSetting::count());
        $before = PlatformFeeTier::count();
        $this->assertGreaterThan(0, $before);

        PlatformFeeSetting::first()->update(['model' => PlatformFeeSetting::COMBINED, 'max_effective_rate' => 0.3]);
        PlatformFeeTier::where('kind', PlatformFeeTier::FIXED)->delete();

        $this->seed(PlatformFeeSeeder::class);

        $setting = PlatformFeeSetting::first();
        $this->assertSame(PlatformFeeSetting::COMBINED, $setting->model);
        $this->assertSame(0.3, $setting->max_effective_rate);
        $this->assertSame(0, PlatformFeeTier::where('kind', PlatformFeeTier::FIXED)->count());
        $this->assertSame(1, PlatformFeeSetting::count());
    }

    public function testFeeTablesHaveNoDemoKey()
    {
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('platform_fee_tiers', 'demo_key'));
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('platform_fee_settings', 'demo_key'));
    }
}
