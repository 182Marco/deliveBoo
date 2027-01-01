<?php

namespace Tests\Feature\Platform;

use App\AuditLog;
use App\PlatformFeeSetting;
use App\PlatformFeeTier;
use App\Platform\FeeSchedule;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\SeededFixtures;
use Tests\TestCase;

// PIANO_FEE_UX step 5: one atomic save of the whole configuration (model, percentage, brackets, cap, margin).
class FeeConfigurationSaveTest extends TestCase
{
    use RefreshDatabase, SeededFixtures;

    private function admin(): User
    {
        return User::where('email', config('demo.accounts.admin.email'))->firstOrFail();
    }

    /** a complete, valid draft: combined model, percentage 18, both sets */
    private function draft(array $overrides = []): array
    {
        return array_merge([
            'model' => 'combined',
            'commission_percent' => 18,
            'max_effective_rate' => 20,
            'min_margin_per_order' => 0.5,
            'fixed' => [
                ['from_amount' => 0, 'to_amount' => 20, 'value' => 1.5],
                ['from_amount' => 20, 'to_amount' => null, 'value' => 2.5],
            ],
            'progressive' => [
                ['from_amount' => 0, 'to_amount' => 1000, 'value' => 5],
                ['from_amount' => 1000, 'to_amount' => null, 'value' => 8],
            ],
        ], $overrides);
    }

    /** everything the save can touch, as it is stored */
    private function stored(): array
    {
        $s = PlatformFeeSetting::first();

        return ['model' => $s?->model, 'commission_rate' => $s?->commission_rate, 'max_effective_rate' => $s?->max_effective_rate,
            'min_margin_per_order' => $s?->min_margin_per_order,
            'tiers' => PlatformFeeTier::orderBy('kind')->orderBy('sort')->get(['kind', 'from_amount', 'to_amount', 'value'])->toArray()];
    }

    public function test_the_whole_configuration_is_saved_in_one_request_and_audited_once(): void
    {
        $this->actingAs($this->admin())->putJson('/platform/fees/configuration', $this->draft())
            ->assertOk()->assertJsonPath('saved', true)
            ->assertJsonPath('configuration.model', 'combined')
            ->assertJsonPath('configuration.commission_rate', 0.18);

        $s = PlatformFeeSetting::first();
        $this->assertSame('combined', $s->model);
        $this->assertEqualsWithDelta(0.18, $s->commission_rate, 0.00001);
        $this->assertEqualsWithDelta(0.20, $s->max_effective_rate, 0.00001);
        $this->assertEqualsWithDelta(0.5, $s->min_margin_per_order, 0.00001);
        $this->assertSame(2, PlatformFeeTier::where('kind', 'fixed')->count());
        $this->assertSame(2, PlatformFeeTier::where('kind', 'progressive')->count());
        $this->assertSame(1, AuditLog::where('action', AuditLog::FEE_CONFIGURATION_SAVED)->count());
        $this->assertSame(0, AuditLog::where('action', AuditLog::FEE_TIERS_REPLACED)->count(), 'one audit row for the whole save');
        // the schedule read by the dashboards is the new one
        $this->assertEqualsWithDelta(0.18, FeeSchedule::load()->legacyRate(), 0.00001);
    }

    public function test_an_invalid_draft_changes_nothing(): void
    {
        $before = $this->stored();
        // the fixed set has a gap (10 to 20 is missing): the model uses it, so nothing is written
        $bad = $this->draft(['model' => 'fixed', 'progressive' => [], 'fixed' => [
            ['from_amount' => 0, 'to_amount' => 10, 'value' => 1.5],
            ['from_amount' => 20, 'to_amount' => null, 'value' => 2.5],
        ]]);

        $this->actingAs($this->admin())->putJson('/platform/fees/configuration', $bad)->assertStatus(422)->assertJsonValidationErrors(['fixed.1.from_amount']);

        $this->assertSame($before, $this->stored());
        $this->assertSame(0, AuditLog::where('action', AuditLog::FEE_CONFIGURATION_SAVED)->count());
    }

    public function test_a_rejected_percentage_changes_nothing(): void
    {
        $before = $this->stored();
        $this->actingAs($this->admin())->putJson('/platform/fees/configuration', $this->draft(['commission_percent' => 0]))
            ->assertStatus(422)->assertJsonValidationErrors(['commission_percent']);
        $this->assertSame($before, $this->stored());
    }

    public function test_a_draft_without_the_cap_and_the_margin_clears_them(): void
    {
        $this->actingAs($this->admin())->putJson('/platform/fees/configuration', $this->draft())->assertOk();
        $this->actingAs($this->admin())->putJson('/platform/fees/configuration', $this->draft(['max_effective_rate' => null, 'min_margin_per_order' => null]))->assertOk();

        $s = PlatformFeeSetting::first();
        $this->assertNull($s->max_effective_rate);
        $this->assertNull($s->min_margin_per_order);
    }

    public function test_the_unused_kind_may_be_empty_but_not_invalid(): void
    {
        // a fixed model does not use the progressive set: an empty progressive set is fine, a broken one is refused
        $this->actingAs($this->admin())->putJson('/platform/fees/configuration', $this->draft(['model' => 'fixed', 'progressive' => []]))->assertOk();
        $before = $this->stored();
        $this->actingAs($this->admin())->putJson('/platform/fees/configuration', $this->draft(['model' => 'fixed', 'progressive' => [
            ['from_amount' => 5, 'to_amount' => null, 'value' => 5],
        ]]))->assertStatus(422);
        $this->assertSame($before, $this->stored());
    }

    public function test_a_customer_cannot_save_the_configuration(): void
    {
        $customer = User::where('role', User::CUSTOMER)->firstOrFail();
        $this->actingAs($customer)->putJson('/platform/fees/configuration', $this->draft())->assertForbidden();
    }
}
