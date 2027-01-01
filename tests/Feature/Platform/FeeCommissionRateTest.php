<?php

namespace Tests\Feature\Platform;

use App\Platform\FeeSchedule;
use App\PlatformFeeSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// PIANO_FEE_UX §1 / I1: the percentage commission is stored in platform_fee_settings.commission_rate; NULL means the config default,
// so existing databases keep the numbers they had. FeeSchedule is the only reader of the rate.
class FeeCommissionRateTest extends TestCase
{
    use RefreshDatabase;

    public function test_without_a_saved_rate_the_schedule_uses_the_config_default(): void
    {
        config(['platform.commission_rate' => 0.25]);
        PlatformFeeSetting::query()->delete();
        FeeSchedule::forget();

        $this->assertSame(0.25, FeeSchedule::load()->legacyRate());
    }

    public function test_a_null_rate_in_the_row_falls_back_to_the_config_default(): void
    {
        config(['platform.commission_rate' => 0.18]);
        PlatformFeeSetting::query()->delete();
        PlatformFeeSetting::create(['model' => PlatformFeeSetting::LEGACY, 'commission_rate' => null]);
        FeeSchedule::forget();

        $this->assertSame(0.18, FeeSchedule::load()->legacyRate());
    }

    public function test_a_saved_rate_is_read_by_the_schedule_and_changes_its_version(): void
    {
        config(['platform.commission_rate' => 0.25]);
        PlatformFeeSetting::query()->delete();
        PlatformFeeSetting::create(['model' => PlatformFeeSetting::LEGACY, 'commission_rate' => 0.1500]);
        FeeSchedule::forget();
        $schedule = FeeSchedule::load();

        $this->assertSame(0.15, $schedule->legacyRate());
        $this->assertSame('legacy', $schedule->effectiveModel());

        $before = $schedule->version();
        PlatformFeeSetting::query()->update(['commission_rate' => 0.2000]);
        FeeSchedule::forget();
        $this->assertNotSame($before, FeeSchedule::load()->version(), 'the cache key must change with the rate');
    }
}
