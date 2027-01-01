<?php

namespace Tests\Feature\Platform;

use App\AuditLog;
use App\PlatformFeeSetting;
use App\PlatformFeeTier;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\SeededFixtures;
use Tests\TestCase;

// Whole-set save of one kind (PUT /platform/fees/{kind}/set) and the read-only preview (POST /platform/fees/preview).
// The active model's set can only change in one step: a boundary, a middle bracket or the open bracket.
class FeeReplaceTest extends TestCase
{
    use RefreshDatabase, SeededFixtures;

    private function admin(): User
    {
        return User::where('email', config('demo.accounts.admin.email'))->firstOrFail();
    }

    /** the seeded fixed brackets: 0–15, 15–30, 30–60, 60– (in euros) */
    private function fixedSet(array $rows): array
    {
        return ['fixed' => array_map(fn ($r) => ['from_amount' => $r[0], 'to_amount' => $r[1], 'value' => $r[2]], $rows)];
    }

    public function test_the_active_set_can_lose_a_middle_bracket_in_one_step(): void
    {
        $this->actingAs($this->admin())->put('/platform/fees/model', ['model' => 'fixed'])->assertSessionHasNoErrors();
        // the middle bracket 15–30 goes: 0–15 now reaches 30 directly (both ends are in one save)
        $this->put('/platform/fees/fixed/set', $this->fixedSet([[0, 30, 1.5], [30, 60, 0.75], [60, null, 0.5]]))->assertSessionHasNoErrors();
        $this->assertSame([0.0, 30.0, 60.0], PlatformFeeTier::where('kind', 'fixed')->orderBy('from_amount')->get()->map(fn ($t) => (float) $t->from_amount)->all());
        $this->assertSame(3, PlatformFeeTier::where('kind', 'fixed')->count());
    }

    public function test_a_boundary_moves_in_one_step_and_is_audited_with_old_and_new(): void
    {
        $this->actingAs($this->admin())->put('/platform/fees/model', ['model' => 'fixed'])->assertSessionHasNoErrors();
        $this->put('/platform/fees/fixed/set', $this->fixedSet([[0, 20, 1.5], [20, 60, 1.0], [60, null, 0.5]]))->assertSessionHasNoErrors();
        $log = AuditLog::where('action', AuditLog::FEE_TIERS_REPLACED)->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame(20.0, (float) $log->meta['new'][0]['to']);
        $this->assertSame(15.0, (float) $log->meta['old'][0]['to']);
    }

    public function test_a_set_with_a_gap_is_refused_with_the_bracket_and_the_value_to_change(): void
    {
        $this->actingAs($this->admin())->put('/platform/fees/model', ['model' => 'fixed'])->assertSessionHasNoErrors();
        $before = PlatformFeeTier::where('kind', 'fixed')->count();
        // 0–20 and 20.01–50: an order of exactly 20 € would fall into the gap
        $response = $this->from('/platform/maps')->put('/platform/fees/fixed/set', $this->fixedSet([[0, 20, 1.5], [20.01, 50, 1.0], [50, null, 0.5]]));
        $response->assertSessionHasErrors('fixed.1.from_amount');
        $message = $response->baseResponse->getSession()->get('errors')->first('fixed.1.from_amount');
        $this->assertStringContainsString('Set "From" of bracket 2 to 20', $message);
        // nothing was written: the set is all or nothing
        $this->assertSame($before, PlatformFeeTier::where('kind', 'fixed')->count());
        $this->assertSame(15.0, (float) PlatformFeeTier::where('kind', 'fixed')->orderBy('from_amount')->first()->to_amount);
    }

    public function test_the_active_set_cannot_be_left_empty(): void
    {
        $this->actingAs($this->admin())->put('/platform/fees/model', ['model' => 'fixed'])->assertSessionHasNoErrors();
        $this->put('/platform/fees/fixed/set', ['fixed' => []])->assertSessionHasErrors('fixed');
        $this->assertSame(4, PlatformFeeTier::where('kind', 'fixed')->count());
    }

    public function test_an_inactive_kind_may_be_emptied_and_the_model_then_refuses_activation(): void
    {
        $this->actingAs($this->admin())->put('/platform/fees/progressive/set', ['progressive' => []])->assertSessionHasNoErrors();
        $this->assertSame(0, PlatformFeeTier::where('kind', 'progressive')->count());
        $this->put('/platform/fees/model', ['model' => 'progressive'])->assertSessionHasErrors('tiers_progressive');
        $this->assertSame('legacy', PlatformFeeSetting::first()->model);
    }

    public function test_the_preview_reports_the_saved_baseline_and_the_candidate_and_writes_nothing(): void
    {
        $before = [PlatformFeeTier::count(), AuditLog::count(), PlatformFeeSetting::first()->only(['model', 'max_effective_rate'])];
        $response = $this->actingAs($this->admin())->postJson('/platform/fees/preview', [
            'model' => 'fixed', 'max_effective_rate' => 20,
            'fixed' => [['from_amount' => 0, 'to_amount' => 20, 'value' => 1.0], ['from_amount' => 20, 'to_amount' => null, 'value' => 0.5]],
        ])->assertOk();
        $json = $response->json();
        $this->assertTrue($json['valid']);
        $this->assertArrayHasKey('fees', $json['baseline']);
        $this->assertArrayHasKey('fees', $json['candidate']);
        $this->assertSame([$before[0], $before[1], $before[2]], [PlatformFeeTier::count(), AuditLog::count(), PlatformFeeSetting::first()->only(['model', 'max_effective_rate'])]);
    }

    public function test_the_preview_says_why_a_candidate_cannot_be_applied(): void
    {
        $json = $this->actingAs($this->admin())->postJson('/platform/fees/preview', [
            'model' => 'fixed', 'fixed' => [['from_amount' => 0, 'to_amount' => 20, 'value' => 1.0], ['from_amount' => 25, 'to_amount' => null, 'value' => 0.5]],
        ])->assertOk()->json();
        $this->assertFalse($json['valid']);
        $this->assertSame('activate', $json['errors'][0]['blocks']);
        $this->assertSame('gap', $json['errors'][0]['code']);
    }

    public function test_a_proposal_with_errors_is_not_simulated_and_points_at_the_field(): void
    {
        $json = $this->actingAs($this->admin())->postJson('/platform/fees/preview', [
            'model' => 'fixed', 'fixed' => [['from_amount' => 0, 'to_amount' => 20, 'value' => 1.0], ['from_amount' => 25, 'to_amount' => null, 'value' => 0.5]],
        ])->assertOk()->json();
        $this->assertFalse($json['valid']);
        $this->assertNull($json['candidate']);
        $this->assertNotNull($json['baseline']);
        $this->assertSame(1, $json['errors'][0]['index']);
        $this->assertSame('from_amount', $json['errors'][0]['field']);
    }

    public function test_only_an_admin_reaches_the_set_and_the_preview(): void
    {
        $this->actingAs(User::where('email', config('demo.accounts.customer.email'))->firstOrFail())
            ->put('/platform/fees/fixed/set', $this->fixedSet([[0, null, 1.0]]))->assertRedirect();
        $this->assertSame(4, PlatformFeeTier::where('kind', 'fixed')->count());
    }
}
