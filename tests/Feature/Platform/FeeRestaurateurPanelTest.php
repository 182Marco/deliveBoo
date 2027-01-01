<?php

namespace Tests\Feature\Platform;

use App\PlatformFeeSetting;
use App\PlatformFeeTier;
use App\Platform\FeeSchedule;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\SeededFixtures;
use Tests\TestCase;

// PIANO_FEE_UX step 9: the restaurateur sees the model really applied, its rules only, and the cap whenever it applies to
// the model (also the percentage). The internal Advisor margin is never shown to restaurateurs.
class FeeRestaurateurPanelTest extends TestCase
{
    use RefreshDatabase, SeededFixtures;

    private function admin(): User
    {
        return User::where('email', config('demo.accounts.admin.email'))->firstOrFail();
    }

    private function restaurateur(): User
    {
        return User::where('email', config('demo.accounts.restaurateur.email'))->firstOrFail();
    }

    private function panel(): string
    {
        return $this->actingAs($this->restaurateur())->get('/admin/stats')->assertOk()->getContent();
    }

    public function test_the_percentage_with_its_saved_rate_and_its_cap_is_stated(): void
    {
        $this->actingAs($this->admin())->putJson('/platform/fees/configuration', [
            'model' => 'legacy', 'commission_percent' => 12, 'max_effective_rate' => 8, 'min_margin_per_order' => null, 'fixed' => [], 'progressive' => [],
        ])->assertOk();

        $html = $this->panel();
        $this->assertStringContainsString(__('partner.fees.legacy', ['rate' => '12%']), $html);
        $this->assertStringContainsString(__('partner.fees.cap', ['rate' => '8%']), $html, 'the cap applies to the percentage too');
        $this->assertStringNotContainsString('25%', $html, 'no stale 25% reference');
    }

    public function test_the_percentage_without_a_cap_says_there_is_no_cap(): void
    {
        $this->actingAs($this->admin())->putJson('/platform/fees/configuration', [
            'model' => 'legacy', 'commission_percent' => 12, 'max_effective_rate' => null, 'min_margin_per_order' => null, 'fixed' => [], 'progressive' => [],
        ])->assertOk();

        $this->assertStringContainsString(__('partner.fees.noCap'), $this->panel());
    }

    public function test_a_fixed_model_shows_only_its_own_rules_and_never_the_advisor_margin(): void
    {
        $this->actingAs($this->admin())->putJson('/platform/fees/configuration', [
            'model' => 'fixed', 'commission_percent' => 25, 'max_effective_rate' => null, 'min_margin_per_order' => 0.77,
            'fixed' => [['from_amount' => 0, 'to_amount' => null, 'value' => 1.9]], 'progressive' => [],
        ])->assertOk();

        $html = $this->panel();
        $this->assertStringContainsString(__('platform.fees.fixed.title'), $html);
        $this->assertStringNotContainsString(__('platform.fees.progressive.title'), $html);
        $this->assertStringNotContainsString(__('partner.fees.legacy', ['rate' => '25%']), $html);
        $this->assertStringNotContainsString('0.77', $html, 'the Advisor margin is internal');
        $this->assertStringNotContainsString('€0.77', $html);
    }

    public function test_the_applied_model_is_the_one_the_panel_shows_not_the_one_merely_saved(): void
    {
        // combined is saved, but its progressive set is missing: the engine falls back to the percentage, and the panel says so
        $setting = PlatformFeeSetting::firstOrCreate([], ['model' => PlatformFeeSetting::LEGACY]);
        $setting->model = PlatformFeeSetting::COMBINED;
        $setting->save();
        PlatformFeeTier::where('kind', PlatformFeeTier::PROGRESSIVE)->delete();
        FeeSchedule::forget();

        $html = $this->panel();
        $this->assertStringContainsString(__('platform.fees.models.'.PlatformFeeSetting::LEGACY), $html);
        $this->assertStringNotContainsString('data-fee-combined', $html);
    }
}
