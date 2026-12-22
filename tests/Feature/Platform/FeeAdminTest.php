<?php

namespace Tests\Feature\Platform;

use App\AuditLog;
use App\PlatformFeeSetting;
use App\PlatformFeeTier;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\SeededFixtures;
use Tests\TestCase;

// Fee configuration of the admin under the map (steps 6 and 7 of .claude/plans/PIANO_FEE_PIATTAFORMA.md)
class FeeAdminTest extends TestCase
{
    use RefreshDatabase, SeededFixtures;

    private function admin(): User
    {
        return User::where('email', config('demo.accounts.admin.email'))->firstOrFail();
    }

    private function customer(): User
    {
        return User::where('email', config('demo.accounts.customer.email'))->firstOrFail();
    }

    private function tier(string $kind, int $nth = 0): PlatformFeeTier
    {
        return PlatformFeeTier::where('kind', $kind)->orderBy('from_amount')->get()[$nth];
    }

    public function testTheMapsTabShowsBothSectionsAndTheConstraintsUnderTheMap()
    {
        $this->actingAs($this->admin());
        $this->get('/platform/maps')->assertOk()
            ->assertSee(__('platform.fees.fixed.title'))->assertSee(__('platform.fees.progressive.title'))
            ->assertSee(__('platform.fees.constraints.capField'))->assertSee('data-fee-edit', false)->assertSee('feeTierDialog', false)
            ->assertSeeInOrder(['id="platform-map"', 'id="fees"'], false);
    }

    public function testOnlyAnAdminReachesTheActions()
    {
        $tier = $this->tier('fixed');
        $calls = [
            ['put', '/platform/fees/model', ['model' => 'fixed']],
            ['put', '/platform/fees/constraints', ['max_effective_rate' => 20]],
            ['post', '/platform/fees/fixed', ['from_amount' => 100, 'value' => 1]],
            ['put', "/platform/fees/{$tier->id}", ['from_amount' => 0, 'value' => 9]],
            ['delete', "/platform/fees/{$tier->id}", []],
        ];
        foreach ($calls as [$method, $url, $data]) {
            $this->{$method}($url, $data)->assertRedirect('/login');
            $this->actingAs($this->customer())->{$method}($url, $data)->assertRedirect('/');
            $this->actingAs($this->owner())->{$method}($url, $data)->assertRedirect('/admin');
            auth()->logout();
        }
        $this->assertSame(PlatformFeeSetting::LEGACY, PlatformFeeSetting::first()->model);
        $this->assertSame(1.5, $tier->fresh()->value);
    }

    public function testChangingTheModelIsAuditedAndUsesTheSeededBrackets()
    {
        $this->actingAs($this->admin())->put('/platform/fees/model', ['model' => 'combined'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('combined', PlatformFeeSetting::first()->model);
        $log = AuditLog::where('action', AuditLog::FEE_MODEL_CHANGED)->latest('id')->first();
        $this->assertSame(['legacy', 'combined'], $log->meta['changes']['model']);
        $this->assertSame($this->admin()->id, $log->actor_id);

        $this->put('/platform/fees/model', ['model' => 'nonsense'])->assertSessionHasErrors('model');
    }

    public function testATierIsEditedWithAnAuditRowOfOldAndNewValues()
    {
        $tier = $this->tier('progressive');
        $this->actingAs($this->admin())->put("/platform/fees/{$tier->id}", ['from_amount' => 0, 'to_amount' => 3000, 'value' => 12.5])->assertSessionHasNoErrors();

        $this->assertSame(0.125, $tier->fresh()->value);   // a percentage in the form, a fraction in the database
        $log = AuditLog::where('action', AuditLog::FEE_TIER_UPDATED)->latest('id')->first();
        $this->assertSame(0.15, $log->meta['old']['value']);
        $this->assertSame(0.125, $log->meta['new']['value']);
    }

    public function testASetInUseMustStayValid()
    {
        $this->actingAs($this->admin())->put('/platform/fees/model', ['model' => 'progressive'])->assertSessionHasNoErrors();
        $middle = $this->tier('progressive', 1);

        // a gap in the brackets of the active model is refused and nothing changes
        $this->put("/platform/fees/{$middle->id}", ['from_amount' => 3500, 'to_amount' => 8000, 'value' => 20])->assertSessionHasErrors('tiers_progressive');
        $this->assertSame(3000.0, $middle->fresh()->from_amount);
        $this->delete("/platform/fees/{$middle->id}")->assertSessionHasErrors('tiers_progressive');
        $this->assertNotNull($middle->fresh());
    }

    public function testAKindThatIsNotInUseCanBeEditedStepByStep()
    {
        // the model is "legacy": the fixed brackets are free to be rearranged
        $last = $this->tier('fixed', 3);
        $this->actingAs($this->admin())->put("/platform/fees/{$last->id}", ['from_amount' => 60, 'to_amount' => 100, 'value' => 0.5])->assertSessionHasNoErrors();
        $this->post('/platform/fees/fixed', ['from_amount' => 100, 'value' => 0.25])->assertSessionHasNoErrors();
        $this->assertSame(5, PlatformFeeTier::where('kind', 'fixed')->count());
        // and the model cannot be switched to it while it is broken: the last bracket has a limit
        PlatformFeeTier::where('kind', 'fixed')->where('from_amount', 100)->delete();
        $this->put('/platform/fees/model', ['model' => 'fixed'])->assertSessionHasErrors('tiers_fixed');
        $this->assertSame('legacy', PlatformFeeSetting::first()->model);
    }

    public function testConstraintsAreStoredAsAFractionAndAudited()
    {
        $this->actingAs($this->admin())->put('/platform/fees/constraints', ['max_effective_rate' => 18.5, 'min_margin_per_order' => 0.75])->assertSessionHasNoErrors();
        $s = PlatformFeeSetting::first();
        $this->assertSame(0.185, $s->max_effective_rate);
        $this->assertSame(0.75, $s->min_margin_per_order);
        $this->assertSame(1, AuditLog::where('action', AuditLog::FEE_CONSTRAINTS_CHANGED)->count());

        // saving the same values writes no new audit row; empty = no constraint
        $this->put('/platform/fees/constraints', ['max_effective_rate' => 18.5, 'min_margin_per_order' => 0.75]);
        $this->assertSame(1, AuditLog::where('action', AuditLog::FEE_CONSTRAINTS_CHANGED)->count());
        $this->put('/platform/fees/constraints', ['max_effective_rate' => '', 'min_margin_per_order' => ''])->assertSessionHasNoErrors();
        $this->assertNull(PlatformFeeSetting::first()->max_effective_rate);

        foreach ([['max_effective_rate' => 0], ['max_effective_rate' => 101], ['min_margin_per_order' => -1]] as $bad) {
            $this->put('/platform/fees/constraints', $bad)->assertSessionHasErrors(array_key_first($bad));
        }
    }

    public function testConstraintInputsAreVisibleWithSavedValuesAndFieldErrors()
    {
        $this->actingAs($this->admin())->put('/platform/fees/constraints', ['max_effective_rate' => 18.5, 'min_margin_per_order' => 0.75]);
        $this->get('/platform/maps?from=2020-01-01&to=2027-12-31')->assertOk()
            ->assertSee('name="max_effective_rate"', false)->assertSee('name="min_margin_per_order"', false)
            ->assertSee('value="18.5"', false)->assertSee('value="0.75"', false)->assertDontSee('feeConstraintDialog', false);

        foreach ([['max_effective_rate' => 'abc'], ['max_effective_rate' => 101], ['min_margin_per_order' => 1001]] as $bad) {
            $this->from('/platform/maps')->put('/platform/fees/constraints', $bad)->assertSessionHasErrors(array_key_first($bad));
        }
        $s = PlatformFeeSetting::first();
        $this->assertSame(0.185, $s->max_effective_rate);
        $this->assertSame(0.75, $s->min_margin_per_order);
    }

    public function testAnIncompatibleConstraintPairIsShownNotHidden()
    {
        $this->actingAs($this->admin())->put('/platform/fees/constraints', ['max_effective_rate' => 1, 'min_margin_per_order' => 900]);
        $this->get('/platform/maps?from=2020-01-01&to=2027-12-31')->assertOk()->assertSee('These constraints cannot be met together', false);
        // compatible constraints show no warning
        $this->put('/platform/fees/constraints', ['max_effective_rate' => 90, 'min_margin_per_order' => 0.5]);
        $this->get('/platform/maps?from=2020-01-01&to=2027-12-31')->assertOk()->assertDontSee('These constraints cannot be met together', false);
    }

    public function testTheSavedConfigurationDrivesTheDashboard()
    {
        $this->actingAs($this->admin());
        $before = $this->get('/platform/charts?from=2020-01-01&to=2027-12-31')->assertOk()->getContent();
        $this->put('/platform/fees/model', ['model' => 'fixed']);
        $after = $this->get('/platform/charts?from=2020-01-01&to=2027-12-31')->assertOk()
            ->assertSee(__('platform.charts.kpi.revenueHintModel', ['model' => __('platform.fees.models.fixed')]), false)->getContent();
        $this->assertNotSame($before, $after);
    }
}
