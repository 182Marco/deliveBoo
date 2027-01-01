<?php

namespace Tests\Feature\Platform;

use App\AuditLog;
use App\Platform\FeeSchedule;
use App\PlatformFeeSetting;
use App\PlatformFeeTier;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\SeededFixtures;
use Tests\TestCase;

// The admin editor end to end: a whole set saved at once, the restaurateur's read-only panel showing exactly the active
// rules, the preview that writes nothing, and the cache key that changes with the configuration
class FeeEditorTest extends TestCase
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

    /** the fixed set used by the tests: three brackets, the middle one is the one the old editor could not touch */
    private function fixedSet(): array
    {
        return ['fixed' => [
            ['from_amount' => 0, 'to_amount' => 20, 'value' => 1.5],
            ['from_amount' => 20, 'to_amount' => 60, 'value' => 2.25],
            ['from_amount' => 60, 'to_amount' => null, 'value' => 2.5],
        ]];
    }

    private function progressiveSet(): array
    {
        return ['progressive' => [
            ['from_amount' => 0, 'to_amount' => 5000, 'value' => 20],
            ['from_amount' => 5000, 'to_amount' => null, 'value' => 15],
        ]];
    }

    private function useModel(string $model): void
    {
        $this->actingAs($this->admin())->put('/platform/fees/model', ['model' => $model])->assertRedirect();
    }

    private function save(string $kind, array $rows): void
    {
        $this->actingAs($this->admin())->put("/platform/fees/{$kind}/set", [$kind => $rows])->assertRedirect();
    }

    private function panel(): string
    {
        return $this->actingAs($this->restaurateur())->get('/admin/stats')->assertOk()->getContent();
    }

    public function testTheWholeSetIsSavedAtOnceAndTheRestaurateurSeesTheSameBrackets()
    {
        $this->useModel(PlatformFeeSetting::FIXED);
        $this->actingAs($this->admin())->put('/platform/fees/fixed/set', $this->fixedSet())->assertRedirect();

        // the stored set is exactly the one posted, the middle bracket included
        $stored = PlatformFeeTier::where('kind', PlatformFeeTier::FIXED)->orderBy('from_amount')->get();
        $this->assertSame([0.0, 20.0, 60.0], $stored->pluck('from_amount')->map(fn ($v) => (float) $v)->all());
        $this->assertSame([1.5, 2.25, 2.5], $stored->pluck('value')->map(fn ($v) => (float) $v)->all());

        // the engine reads the same rules, and the restaurateur's panel shows them
        $this->assertSame(2.25, (float) FeeSchedule::load()->fixed[1]['value']);
        $html = $this->panel();
        $this->assertStringContainsString('€2.25', $html);
        $this->assertStringContainsString('€2.50', $html);
        $this->assertStringNotContainsString(__('platform.fees.progressive.title'), $html);
    }

    public function testAMiddleBracketCanBeEditedAndDeletedInOneSaveWithoutChangingTheModel()
    {
        $this->useModel(PlatformFeeSetting::FIXED);
        $this->save('fixed', $this->fixedSet()['fixed']);
        $before = PlatformFeeSetting::query()->first()->model;

        // delete the middle bracket and move the limit of the first one, in a single set
        $this->save('fixed', [
            ['from_amount' => 0, 'to_amount' => 30, 'value' => 1.0],
            ['from_amount' => 30, 'to_amount' => null, 'value' => 3.0],
        ]);

        $this->assertSame($before, PlatformFeeSetting::query()->first()->model, 'the model is not changed to edit a bracket');
        $this->assertSame(2, PlatformFeeTier::where('kind', PlatformFeeTier::FIXED)->count());
        $this->assertSame(30.0, (float) PlatformFeeTier::where('kind', PlatformFeeTier::FIXED)->orderBy('from_amount')->first()->to_amount);
        $this->assertStringContainsString('€3.00', $this->panel());
        $this->assertStringNotContainsString('€2.25', $this->panel());
    }

    public function testAProgressiveSetCanBeReplacedAndTheRestaurateurSeesOnlyItsRules()
    {
        $this->useModel(PlatformFeeSetting::PROGRESSIVE);
        $this->save('progressive', $this->progressiveSet()['progressive']);
        $html = $this->panel();
        $this->assertStringContainsString(__('platform.fees.progressive.title'), $html);
        $this->assertStringNotContainsString(__('platform.fees.fixed.title'), $html);
        $this->assertStringContainsString('20%', $html);
        $this->assertStringContainsString('15%', $html);
        $this->assertStringNotContainsString(__('partner.fees.legacy', ['rate' => '25%']), $html, 'no obsolete flat 25%');
    }

    public function testCombinedShowsBothComponentsAndExplainsTheCapAppliesToTheSum()
    {
        $this->useModel(PlatformFeeSetting::COMBINED);
        $this->save('fixed', $this->fixedSet()['fixed']);
        $this->save('progressive', $this->progressiveSet()['progressive']);
        $this->actingAs($this->admin())->put('/platform/fees/constraints', ['max_effective_rate' => 6, 'min_margin_per_order' => null])->assertRedirect();

        $html = $this->panel();
        $this->assertStringContainsString(__('platform.fees.fixed.title'), $html);
        $this->assertStringContainsString(__('platform.fees.progressive.title'), $html);
        $this->assertStringContainsString('data-fee-combined', $html);
        $this->assertStringContainsString(__('partner.fees.combined'), $html);
        $this->assertStringContainsString('data-fee-cap', $html);
        $this->assertStringContainsString('6%', $html);
    }

    public function testFixedModelDoesNotShowTheInactiveProgressiveBracketsOrAnyCapItDoesNotApply()
    {
        $this->useModel(PlatformFeeSetting::FIXED);
        $this->save('fixed', $this->fixedSet()['fixed']);
        $this->actingAs($this->admin())->put('/platform/fees/progressive/set', $this->progressiveSet())->assertRedirect();
        $this->actingAs($this->admin())->put('/platform/fees/constraints', ['max_effective_rate' => 6, 'min_margin_per_order' => null])->assertRedirect();

        $html = $this->panel();
        $this->assertStringContainsString(__('platform.fees.fixed.title'), $html);
        $this->assertStringNotContainsString(__('platform.fees.progressive.title'), $html, 'an inactive kind is not shown as applied');
        $this->assertStringNotContainsString(__('partner.fees.combined'), $html);
        $this->assertStringContainsString('6%', $html, 'the cap applies to the fixed model too');
    }

    public function testTheLegacyFlatRateIsShownOnlyWhileTheLegacyModelIsActive()
    {
        $this->useModel(PlatformFeeSetting::FIXED);
        $this->assertStringNotContainsString(__('partner.fees.legacy', ['rate' => '25%']), $this->panel());

        $this->useModel(PlatformFeeSetting::LEGACY);
        $this->assertStringContainsString(__('partner.fees.legacy', ['rate' => '25%']), $this->panel());
    }

    public function testAChangeReachesTheCacheKeyAndTheRestaurateurAtOnce()
    {
        $this->useModel(PlatformFeeSetting::FIXED);
        $this->save('fixed', $this->fixedSet()['fixed']);
        $version = FeeSchedule::load()->version();
        $this->assertStringContainsString('€1.50', $this->panel());

        $this->save('fixed', [['from_amount' => 0, 'to_amount' => null, 'value' => 4.75]]);

        $this->assertNotSame($version, FeeSchedule::load()->version(), 'analytics cache keys change with the configuration');
        $html = $this->panel();
        $this->assertStringContainsString('€4.75', $html);
        $this->assertStringNotContainsString('€1.50', $html);
    }

    public function testThePreviewReadsTheProposalAndWritesNothing()
    {
        $this->useModel(PlatformFeeSetting::FIXED);
        $this->save('fixed', $this->fixedSet()['fixed']);
        $tiers = PlatformFeeTier::orderBy('id')->get(['id', 'kind', 'from_amount', 'to_amount', 'value'])->toArray();
        $setting = PlatformFeeSetting::query()->first()->toJson();
        $audit = AuditLog::count();

        $json = $this->actingAs($this->admin())->postJson('/platform/fees/preview', [
            'model' => PlatformFeeSetting::FIXED,
            'max_effective_rate' => 6,
            'fixed' => [['from_amount' => 0, 'to_amount' => null, 'value' => 9.0]],
        ])->assertOk()->json();

        $this->assertTrue($json['valid']);
        $this->assertNotNull($json['candidate']);
        $this->assertNotNull($json['baseline']);
        $this->assertSame($tiers, PlatformFeeTier::orderBy('id')->get(['id', 'kind', 'from_amount', 'to_amount', 'value'])->toArray());
        $this->assertSame($setting, PlatformFeeSetting::query()->first()->toJson(), 'the preview does not touch the configuration row');
        $this->assertSame($audit, AuditLog::count());
    }

    public function testAProposalWithAGapIsNotSimulatedAndNamesTheRowAndField()
    {
        $json = $this->actingAs($this->admin())->postJson('/platform/fees/preview', [
            'model' => PlatformFeeSetting::FIXED,
            'fixed' => [
                ['from_amount' => 0, 'to_amount' => 20, 'value' => 1.0],
                ['from_amount' => 25, 'to_amount' => null, 'value' => 2.0],
            ],
        ])->assertOk()->json();

        $this->assertFalse($json['valid']);
        $this->assertNull($json['candidate']);
        $this->assertSame('fixed', $json['errors'][0]['kind']);
        $this->assertSame(1, $json['errors'][0]['index']);
        $this->assertSame('from_amount', $json['errors'][0]['field']);
    }

    public function testAnInvalidSetIsRefusedAndTheErrorIsKeyedByItsField()
    {
        $this->useModel(PlatformFeeSetting::FIXED);
        $this->save('fixed', $this->fixedSet()['fixed']);

        $response = $this->actingAs($this->admin())->put('/platform/fees/fixed/set', ['fixed' => [
            ['from_amount' => 0, 'to_amount' => 20, 'value' => 1.0],
            ['from_amount' => 25, 'to_amount' => null, 'value' => 2.0],
        ]]);

        $response->assertSessionHasErrors('fixed.1.from_amount');
        $this->assertSame(3, PlatformFeeTier::where('kind', PlatformFeeTier::FIXED)->count(), 'nothing is written when the set is refused');
    }

    public function testTheEditorIsOneDraftWithOneSaveAndNoSingleBracketDialog()
    {
        $html = $this->actingAs($this->admin())->get('/platform/maps')->assertOk()->getContent();
        // one form, one save: the script posts the whole draft to the atomic endpoint (its URL is in the page data)
        $this->assertStringContainsString('id="feeConfig"', $html);
        preg_match('/<script type="application\/json" id="feeData">(.*?)<\/script>/s', $html, $m);
        $this->assertSame(route('platform.fees.configuration'), json_decode($m[1], true)['urls']['save']);
        $this->assertStringContainsString('data-fee-preview', $html);
        $this->assertStringNotContainsString('data-fee-set', $html);
        $this->assertStringNotContainsString('feeTierDialog', $html);
        $this->assertStringNotContainsString('data-fee-edit="', $html); // the old quick-edit attribute (data-fee-editor is the section)
    }
}
