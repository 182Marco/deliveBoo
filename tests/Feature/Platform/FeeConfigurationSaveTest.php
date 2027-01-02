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

    /** the exact request that answered 500 in production on 2027-01-02 (the column commission_rate was missing: its migration had not been run) */
    private const PRODUCTION_PAYLOAD = '{"model":"combined","commission_percent":25,"max_effective_rate":5,"min_margin_per_order":1,'
        .'"fixed":[{"from_amount":0,"to_amount":null,"value":2}],'
        .'"progressive":[{"from_amount":0,"to_amount":10000,"value":2.25},{"from_amount":10000,"to_amount":null,"value":1.5}]}';

    /** the configuration production had at that moment: the percentage model in use, and brackets left incomplete (two open ones per kind) */
    private function storeProductionConfiguration(): void
    {
        PlatformFeeSetting::query()->delete();
        PlatformFeeTier::query()->delete();
        PlatformFeeSetting::create(['model' => 'legacy', 'max_effective_rate' => 0.05, 'min_margin_per_order' => 1]);
        foreach ([['fixed', 0, 3], ['fixed', 1, 6], ['progressive', 0, 0.01], ['progressive', 19, 0.07]] as $i => [$kind, $from, $value]) {
            PlatformFeeTier::create(['kind' => $kind, 'from_amount' => $from, 'to_amount' => null, 'value' => $value, 'sort' => $i % 2 + 1]);
        }
    }

    public function test_the_payload_that_failed_in_production_is_saved(): void
    {
        $this->storeProductionConfiguration();

        $this->actingAs($this->admin())->putJson('/platform/fees/configuration', json_decode(self::PRODUCTION_PAYLOAD, true))
            ->assertOk()->assertJsonPath('saved', true);

        $this->assertSame(1, PlatformFeeSetting::count());
        $this->assertEquals(['model' => 'combined', 'commission_rate' => 0.25, 'max_effective_rate' => 0.05, 'min_margin_per_order' => 1.0, 'tiers' => [
            ['kind' => 'fixed', 'from_amount' => 0.0, 'to_amount' => null, 'value' => 2.0],
            ['kind' => 'progressive', 'from_amount' => 0.0, 'to_amount' => 10000.0, 'value' => 0.0225],
            ['kind' => 'progressive', 'from_amount' => 10000.0, 'to_amount' => null, 'value' => 0.015],
        ]], $this->stored());
        $this->assertFalse(FeeSchedule::load()->isFallback(), 'the saved model is the one applied');
        $this->assertSame(1, AuditLog::where('action', AuditLog::FEE_CONFIGURATION_SAVED)->count());
    }

    public function test_a_failure_after_the_writes_leaves_the_old_configuration_whole(): void
    {
        $this->storeProductionConfiguration();
        $before = $this->stored();
        // the audit row is the last write of the transaction: settings and brackets have already been replaced when it fails
        $reached = null;
        AuditLog::creating(function () use (&$reached) {
            $reached = $this->stored();
            throw new \RuntimeException('the audit row cannot be written');
        });

        $this->actingAs($this->admin())->putJson('/platform/fees/configuration', json_decode(self::PRODUCTION_PAYLOAD, true))->assertStatus(500);

        $this->assertSame('combined', $reached['model'], 'the failure comes after the new values were written');
        $this->assertSame($before, $this->stored());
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
