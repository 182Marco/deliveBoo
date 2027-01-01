<?php

namespace Tests\Feature\Platform;

use App\AuditLog;
use App\PlatformFeeSetting;
use App\PlatformFeeTier;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\SeededFixtures;
use Tests\TestCase;

// PIANO_FEE_UX step 6: the preview takes the whole draft, is read-only, compares with the saved configuration and explains the
// result with an example computed by the server.
class FeePreviewSummaryTest extends TestCase
{
    use RefreshDatabase, SeededFixtures;

    private function admin(): User
    {
        return User::where('email', config('demo.accounts.admin.email'))->firstOrFail();
    }

    private function percentDraft(float $percent, array $extra = []): array
    {
        return array_merge(['model' => 'legacy', 'commission_percent' => $percent, 'max_effective_rate' => null, 'min_margin_per_order' => null], $extra);
    }

    private function writes(): array
    {
        return [PlatformFeeSetting::query()->get(['model', 'commission_rate', 'max_effective_rate', 'min_margin_per_order'])->toArray(),
            PlatformFeeTier::query()->get(['kind', 'from_amount', 'to_amount', 'value'])->toArray(),
            AuditLog::query()->count()];
    }

    public function test_the_example_order_is_computed_by_the_server_from_the_percentage(): void
    {
        $r = $this->actingAs($this->admin())->postJson('/platform/fees/preview', $this->percentDraft(15))->assertOk()->json();

        $this->assertEquals(30.0, $r['summary']['example']['amount']);
        $this->assertSame('percentage', $r['summary']['example']['candidate']['basis']);
        $this->assertEqualsWithDelta(4.5, $r['summary']['example']['candidate']['fee'], 0.001); // 30 € at 15%: "Foodsy trattiene 4,50 €"
    }

    public function test_the_preview_writes_nothing(): void
    {
        $this->actingAs($this->admin())->putJson('/platform/fees/configuration', $this->percentDraft(20))->assertOk();
        $before = $this->writes();

        $this->actingAs($this->admin())->postJson('/platform/fees/preview', $this->percentDraft(5, ['max_effective_rate' => 3]))->assertOk();

        $this->assertSame($before, $this->writes());
    }

    public function test_the_baseline_is_the_saved_percentage_whatever_the_draft_carries(): void
    {
        $this->actingAs($this->admin())->putJson('/platform/fees/configuration', $this->percentDraft(20))->assertOk();
        $low = $this->actingAs($this->admin())->postJson('/platform/fees/preview', $this->percentDraft(5))->assertOk()->json();
        $high = $this->actingAs($this->admin())->postJson('/platform/fees/preview', $this->percentDraft(40))->assertOk()->json();

        $this->assertSame($low['baseline']['fees'], $high['baseline']['fees']);
        $this->assertNotSame($low['candidate']['fees'], $high['candidate']['fees']);
        // the example baseline is 30 € at the saved 20% = 6 €, whatever the draft says
        $this->assertEqualsWithDelta(6.0, $low['summary']['example']['baseline']['fee'], 0.001);
        $this->assertEqualsWithDelta(6.0, $high['summary']['example']['baseline']['fee'], 0.001);
    }

    public function test_the_summary_counts_every_restaurant_and_the_revenue_move(): void
    {
        $r = $this->actingAs($this->admin())->postJson('/platform/fees/preview', $this->percentDraft(30))->assertOk()->json();
        $s = $r['summary'];

        $this->assertIsInt($s['restaurants']['more']);
        $this->assertIsInt($s['restaurants']['less']);
        $this->assertSame(round($r['candidate']['fees'] - $r['baseline']['fees'], 2), $s['revenue']['delta']);
        $this->assertSame($r['baseline']['label'], $s['baseline_label']);
    }

    public function test_a_draft_without_a_percentage_keeps_the_saved_one(): void
    {
        $this->actingAs($this->admin())->putJson('/platform/fees/configuration', $this->percentDraft(18))->assertOk();
        $r = $this->actingAs($this->admin())->postJson('/platform/fees/preview', ['model' => 'legacy'])->assertOk()->json();

        $this->assertEqualsWithDelta(5.4, $r['summary']['example']['candidate']['fee'], 0.001); // 30 € at the saved 18%
    }
}
