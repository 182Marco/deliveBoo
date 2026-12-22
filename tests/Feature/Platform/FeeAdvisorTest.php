<?php

namespace Tests\Feature\Platform;

use App\Agent\Sql\Actor;
use App\Agent\Tools\SimulateFeesTool;
use App\Analytics\FeeRevenue;
use App\Analytics\Period;
use App\Platform\DataQuality;
use App\Platform\FeeAdvisor;
use App\Platform\FeeDataset;
use App\Platform\FeeSchedule;
use App\Platform\FeeSimulator;
use App\PlatformFeeSetting;
use App\PlatformFeeTier;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Strategic Pricing Advisor on the seeded (synthetic) dataset: it must agree with the dashboards, respect the constraints,
 * declare what the data is and never forecast behaviour. The numbers are checked against FeeSchedule / FeeRevenue, not against fixed values.
 */
class FeeAdvisorTest extends TestCase
{
    use RefreshDatabase;

    private function period(): Period
    {
        return Period::make('2024-01-01', '2026-11-23');
    }

    public function test_the_answer_is_a_simulation_never_a_forecast_and_makes_no_claim_about_the_data_being_demo(): void
    {
        $r = FeeAdvisor::run($this->period());
        $this->assertSame('ok', $r['status']);
        $this->assertStringContainsString('accounting simulation', $r['disclosure']);
        // no blanket statement that the data are demo, synthetic, fictional or not real
        $this->assertDoesNotMatchRegularExpression('/synthetic|demo|fictional|not real|real customers|real market/i', json_encode($r));
        $this->assertStringContainsString('not been commercially validated', $r['disclosure']);
        $this->assertSame(DataQuality::INSUFFICIENT, $r['quality']['labels']['behavioural_forecast']);
        $this->assertStringContainsString('not measurable', $r['elasticity']);
        $json = json_encode($r);
        foreach (['market data', 'validated by', 'will increase', 'net profit', 'guarantee'] as $banned) {
            $this->assertStringNotContainsString($banned, $json);
        }
    }

    public function test_the_recommended_candidate_gives_the_same_fees_as_the_dashboards_once_saved(): void
    {
        $r = FeeAdvisor::run($this->period());
        $this->assertNotEmpty($r['recommendation'], $r['note'] ?? '');
        $c = $r['recommendation'][0]['candidate'];
        $this->assertTrue($c['conforming']);
        // save the candidate exactly as the admin would and read the fee from the very same engine the dashboards use
        PlatformFeeTier::query()->delete();
        PlatformFeeSetting::query()->update(['model' => $c['model'], 'max_effective_rate' => null, 'min_margin_per_order' => null]);
        foreach (['fixed', 'progressive'] as $kind) {
            foreach ($c['brackets'][$kind] as $i => $b) {
                PlatformFeeTier::create(['kind' => $kind, 'from_amount' => $b['from'], 'to_amount' => $b['to'], 'value' => $b['value'], 'sort' => $i]);
            }
        }
        FeeSchedule::forget();
        $dash = FeeRevenue::total($this->period());
        $this->assertEqualsWithDelta($c['result']['fees'], $dash['fee'], 0.02, 'the simulation and the dashboards must agree');
    }

    public function test_a_scenario_is_the_sum_of_its_restaurant_months_and_the_margin_subtracts_the_delivery_cost(): void
    {
        $r = FeeAdvisor::run($this->period());
        $res = $r['recommendation'][0]['candidate']['result'];
        $cost = (float) config('platform.simulated_delivery_cost');
        $this->assertEqualsWithDelta($res['fees'] - $cost * $res['orders'], $res['margin_after_simulated_delivery_cost'], 0.011);
        $this->assertEqualsWithDelta(array_sum(array_column($res['by_month'], 'fees')), $res['fees'], 0.02);
        $a = $r['recommendation'][0]['candidate']['scenario_A_current_commission'];
        $this->assertEqualsWithDelta($a['turnover'] * config('platform.commission_rate'), $a['fees'], 0.01 * $a['restaurant_months'] + 0.01);
        $this->assertSame($a['orders'], $res['orders'], 'every scenario runs on the same orders');
    }

    public function test_the_admins_constraints_are_never_ignored(): void
    {
        $r = FeeAdvisor::run($this->period(), ['max_effective_rate' => 0.12, 'min_margin_per_order' => 0.5]);
        foreach ($r['recommendation'] ?? [] as $rec) {
            $res = $rec['candidate']['result'];
            $this->assertTrue($res['constraints']['meets_constraints']);
            $this->assertSame(0, $res['cap']['months_above_cap']);
            $this->assertGreaterThanOrEqual(0.5, $res['margin_per_order']);
        }
        // an impossible pair is reported, with the closest scenario marked as not conforming
        $x = FeeAdvisor::run($this->period(), ['max_effective_rate' => 0.01, 'min_margin_per_order' => 50.0]);
        $this->assertNull($x['recommendation']);
        $this->assertTrue($x['incompatible_constraints']);
        $this->assertFalse($x['closest_non_conforming']['conforming']);
        $this->assertArrayNotHasKey('stability', $x);
    }

    public function test_stability_is_reported_with_months_and_never_stable_without_coverage(): void
    {
        $r = FeeAdvisor::run($this->period());
        $st = $r['stability'];
        $this->assertContains($st['verdict'], ['stable', 'period_dependent', 'insufficient_coverage']);
        $this->assertNotEmpty($st['chosen_by_month']);
        $this->assertArrayHasKey('anomalous_months', $st);
        // raise the minimum number of months above the dataset: it can never be called stable
        config(['platform.advisor.min_months' => 500]);
        $short = FeeAdvisor::run($this->period());
        $this->assertSame('insufficient_coverage', $short['stability']['verdict']);
        $this->assertSame(DataQuality::INSUFFICIENT, $short['quality']['labels']['historical_comparison']);
    }

    public function test_the_labels_follow_the_configured_thresholds_and_an_empty_period_is_not_an_error(): void
    {
        config(['platform.advisor.min_orders' => 100000000]);
        $low = FeeAdvisor::run($this->period());
        $this->assertSame('insufficient_data', $low['status']);
        $this->assertNull($low['recommendation']);
        $this->assertSame('low', $low['quality']['reliability']);

        config(['platform.advisor.min_orders' => 200]);
        $empty = FeeAdvisor::run(Period::make('1999-01-01', '1999-01-31'));
        $this->assertSame('insufficient_data', $empty['status']);
        $this->assertNull($empty['recommendation']);
        $this->assertSame(0, $empty['quality']['facts']['orders']);
    }

    public function test_quality_facts_come_from_the_data_not_from_constants(): void
    {
        $d = FeeDataset::load($this->period());
        $q = DataQuality::assess($d);
        $this->assertSame($d->orders(), $q['facts']['orders']);
        $this->assertSame($d->restaurants(), $q['facts']['restaurants']);
        $this->assertSame(array_sum($q['facts']['orders_by_month']), $q['facts']['orders']);
        $this->assertContains('no_behavioural_data', $q['reasons']);
        $this->assertContains('fee_experiments', $q['missing_data']);
    }

    public function test_the_tool_is_for_the_admin_only_validates_input_and_writes_nothing(): void
    {
        $admin = Actor::forUser(User::where('email', config('demo.accounts.admin.email'))->firstOrFail());
        $before = [PlatformFeeTier::count(), PlatformFeeSetting::first()->only(['model', 'max_effective_rate', 'min_margin_per_order'])];
        $tool = new SimulateFeesTool;
        [$out, $err] = $tool->execute(['from' => '2024-01-01', 'to' => '2026-11-23'], $admin);
        $this->assertFalse($err);
        $this->assertStringContainsString('accounting simulation', $out);
        $this->assertDoesNotMatchRegularExpression('/synthetic|demo/i', $out);
        $this->assertLessThan(80000, strlen($out), 'a result must fit the tool budget');
        foreach ([['max_effective_rate' => 3], ['min_margin_per_order' => -1], ['from' => 'yesterday'], ['from' => '2026-12-01', 'to' => '2026-01-01'], ['micro_orders_disappear_share' => 2]] as $bad) {
            $this->assertTrue($tool->execute($bad, $admin)[1], json_encode($bad));
        }
        foreach ([Actor::guest(), Actor::forUser(User::where('role', User::CUSTOMER)->first()), Actor::forUser(User::where('role', 'restaurateur')->first())] as $other) {
            [$msg, $e] = $tool->execute([], $other);
            $this->assertTrue($e);
            $this->assertStringContainsString('Unknown tool', $msg);
        }
        $this->assertEquals($before, [PlatformFeeTier::count(), PlatformFeeSetting::first()->only(['model', 'max_effective_rate', 'min_margin_per_order'])]);
    }

    public function test_a_sensitivity_needs_an_explicit_hypothesis_and_is_labelled(): void
    {
        $without = FeeAdvisor::run($this->period());
        $this->assertArrayNotHasKey('sensitivity', $without);
        $with = FeeAdvisor::run($this->period(), ['micro_disappear_share' => 0.5]);
        $this->assertSame('hypothetical_scenario_not_a_forecast', $with['sensitivity']['kind']);
        $this->assertSame(0.5, $with['sensitivity']['hypothesis']['micro_orders_disappearing_share']);
    }
}
