<?php

namespace Tests\Feature\Platform;

use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\SeededFixtures;
use Tests\TestCase;

// Regression (PIANO_FEE_UX §4.2): the preview compares the proposal with the SAVED configuration, and the baseline always keeps
// the saved cap and the saved margin, whatever the proposal says.
class FeeBaselineTest extends TestCase
{
    use RefreshDatabase, SeededFixtures;

    private function admin(): User
    {
        return User::where('email', config('demo.accounts.admin.email'))->firstOrFail();
    }

    private function proposal(?float $cap): array
    {
        return [
            'model' => 'fixed',
            'max_effective_rate' => $cap,
            'fixed' => [
                ['from_amount' => 0, 'to_amount' => 20, 'value' => 1.5],
                ['from_amount' => 20, 'to_amount' => null, 'value' => 2.5],
            ],
        ];
    }

    public function test_the_baseline_is_the_saved_configuration_whatever_cap_the_proposal_carries(): void
    {
        // saved configuration: no model change, a cap of 18%
        $this->actingAs($this->admin())->put('/platform/fees/constraints', ['max_effective_rate' => 18, 'min_margin_per_order' => null])->assertRedirect();

        $withLow = $this->actingAs($this->admin())->postJson('/platform/fees/preview', $this->proposal(5))->assertOk()->json();
        $withHigh = $this->actingAs($this->admin())->postJson('/platform/fees/preview', $this->proposal(60))->assertOk()->json();
        $withNone = $this->actingAs($this->admin())->postJson('/platform/fees/preview', $this->proposal(null))->assertOk()->json();

        $this->assertTrue($withLow['valid']);
        $this->assertSame($withLow['baseline'], $withHigh['baseline'], 'the baseline must not move with the proposed cap');
        $this->assertSame($withLow['baseline'], $withNone['baseline'], 'the baseline must not move with an empty proposed cap');
        // the candidate DOES use the proposed cap
        $this->assertNotSame($withLow['candidate'], $withHigh['candidate']);
    }

    public function test_the_baseline_keeps_the_saved_margin(): void
    {
        $this->actingAs($this->admin())->put('/platform/fees/constraints', ['max_effective_rate' => null, 'min_margin_per_order' => 0.75])->assertRedirect();
        $a = $this->actingAs($this->admin())->postJson('/platform/fees/preview', $this->proposal(null))->assertOk()->json();

        $this->actingAs($this->admin())->put('/platform/fees/constraints', ['max_effective_rate' => null, 'min_margin_per_order' => 4])->assertRedirect();
        $b = $this->actingAs($this->admin())->postJson('/platform/fees/preview', $this->proposal(null))->assertOk()->json();

        // the margin is a constraint, not a fee: the baseline fees do not move with it
        $this->assertSame($a['baseline']['fees'], $b['baseline']['fees']);
        $this->assertTrue($a['valid'] && $b['valid']);
    }

    public function test_an_unchanged_proposal_gives_the_same_numbers_on_both_sides(): void
    {
        $this->actingAs($this->admin())->put('/platform/fees/constraints', ['max_effective_rate' => 18, 'min_margin_per_order' => null])->assertRedirect();
        // the saved model proposed again, with the saved cap: the two sides must match exactly
        $same = ['model' => 'legacy', 'max_effective_rate' => 18];
        $json = $this->actingAs($this->admin())->postJson('/platform/fees/preview', $same)->assertOk()->json();
        $this->assertSame($json['baseline']['fees'], $json['candidate']['fees']);
    }
}
