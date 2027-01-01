<?php

namespace Tests\Unit;

use App\Analytics\Period;
use App\Platform\FeeDataset;
use App\Platform\FeeSchedule;
use App\Platform\FeeSimulator;
use App\PlatformFeeSetting;
use Tests\TestCase;

/** Hand-made dataset: every expected number is worked out in the test. */
class FeeSimulatorTest extends TestCase
{
    protected $seed = false;

    private function data(): FeeDataset
    {
        $ref = new \ReflectionClass(FeeDataset::class);
        $d = $ref->newInstanceWithoutConstructor();
        $ctor = $ref->getConstructor();
        $ctor->setAccessible(true);
        $ctor->invoke($d, Period::make('2026-01-01', '2026-02-28'), 15.0);
        // restaurant 1: january 3 orders (10, 20, 70 = 100), restaurant 2: january 2 orders (12, 8 = 20)
        $d->months = [
            ['id' => 1, 'month' => '2026-01', 'orders' => 3, 'turnover' => 100.0, 'amounts' => [10.0, 20.0, 70.0], 'estimated' => false, 'micro_orders' => 1, 'micro_value' => 10.0],
            ['id' => 2, 'month' => '2026-01', 'orders' => 2, 'turnover' => 20.0, 'amounts' => [8.0, 12.0], 'estimated' => false, 'micro_orders' => 2, 'micro_value' => 20.0],
        ];
        $d->names = [1 => 'A', 2 => 'B'];

        return $d;
    }

    public function test_fixed_fees_are_summed_per_order_and_the_margin_subtracts_the_simulated_delivery_cost(): void
    {
        config(['platform.simulated_delivery_cost' => 5.0]);
        $fixed = [['from' => 0.0, 'to' => 15.0, 'value' => 1.0], ['from' => 15.0, 'to' => null, 'value' => 2.0]];
        $e = (new FeeSimulator($this->data()))->evaluate(FeeSimulator::schedule(PlatformFeeSetting::FIXED, $fixed));
        // 10→1, 20→2, 70→2 = 5 ; 8→1, 12→1 = 2
        $this->assertSame(7.0, $e['fees']);
        $this->assertSame(5, $e['orders']);
        $this->assertSame(25.0, $e['simulated_delivery_cost']);
        $this->assertSame(-18.0, $e['margin_after_simulated_delivery_cost']);
        $this->assertSame(-3.6, $e['margin_per_order']);
        $this->assertSame(3, $e['micro_orders']['count']);
        $this->assertSame(3, $e['micro_orders']['fixed_fee_below_delivery_cost']);
    }

    public function test_the_combined_fee_is_fixed_plus_progressive_and_then_capped(): void
    {
        $fixed = [['from' => 0.0, 'to' => null, 'value' => 4.0]];
        $prog = [['from' => 0.0, 'to' => 50.0, 'value' => 0.10], ['from' => 50.0, 'to' => null, 'value' => 0.20]];
        // restaurant 1: 3×4 = 12 + (5 + 50×0.2 = 15) = 27 ; restaurant 2: 2×4 = 8 + 2 = 10
        $plain = (new FeeSimulator($this->data()))->evaluate(FeeSimulator::schedule(PlatformFeeSetting::COMBINED, $fixed, $prog));
        $this->assertSame(37.0, $plain['fees']);
        // cap 30%: restaurant 1 → min(27, 30) = 27, restaurant 2 → min(10, 6) = 6
        $capped = (new FeeSimulator($this->data(), null, 0.30))->evaluate(FeeSimulator::schedule(PlatformFeeSetting::COMBINED, $fixed, $prog, 0.30));
        $this->assertSame(33.0, $capped['fees']);
        $this->assertSame(1, $capped['cap']['hit_months']);
        $this->assertSame(4.0, $capped['cap']['revenue_lost_to_cap']);
        $this->assertTrue($capped['constraints']['meets_constraints']);
    }

    public function test_the_percentage_is_capped_like_every_model_and_the_cap_is_enforced(): void
    {
        // 25% of 120 would be 30; the cap of 20% of the monthly turnover binds in both months: 20% of 120 = 24
        $sim = new FeeSimulator($this->data(), null, 0.20);
        $a = $sim->evaluate(FeeSimulator::percentageSchedule(0.25));
        $this->assertSame(24.0, $a['fees']);
        $this->assertTrue($a['cap']['enforced']);
        $this->assertSame(2, $a['cap']['months_capped']);
        $this->assertSame(6.0, $a['cap']['revenue_lost_to_cap']);
        $this->assertTrue($a['constraints']['meets_constraints']);
    }

    public function test_an_enforced_cap_is_counted_as_capped_months_and_never_makes_a_candidate_non_conforming(): void
    {
        // a flat 25% fee above a 5% cap: the real schedule cuts it, so the cap binds but is enforced (no violation)
        $sim = new FeeSimulator($this->data(), null, 0.05);
        $c = $sim->evaluate(FeeSimulator::schedule('progressive', [], [['from' => 0.0, 'to' => null, 'value' => 0.25]], 0.05));
        $this->assertTrue($c['cap']['enforced']);
        $this->assertSame(2, $c['cap']['months_capped']);
        $this->assertGreaterThan(0.0, $c['cap']['revenue_lost_to_cap']);
        $this->assertTrue($c['constraints']['meets_constraints']);
        $this->assertTrue($c['constraints']['cap_enforced']);
    }

    public function test_the_percentage_with_a_cap_is_never_a_violation(): void
    {
        $sim = new FeeSimulator($this->data(), null, null);
        $b = $sim->evaluate(new FeeSchedule(PlatformFeeSetting::LEGACY, [], [], 0.05, null, 0.25));
        $this->assertTrue($b['cap']['enforced']);
        $this->assertTrue($b['constraints']['meets_constraints']);
    }

    public function test_the_deltas_are_against_the_saved_baseline_and_name_the_biggest_payers(): void
    {
        $sim = new FeeSimulator($this->data(), null, null);
        $baseline = FeeSimulator::schedule('fixed', [['from' => 0.0, 'to' => null, 'value' => 1.0]]);
        $r = $sim->compare(['cand' => FeeSimulator::schedule('fixed', [['from' => 0.0, 'to' => null, 'value' => 2.0]])], $baseline);
        $this->assertArrayHasKey('baseline', $r);
        $this->assertArrayNotHasKey('A', $r);
        $this->assertSame(round($r['cand']['fees'] - $r['baseline']['fees'], 2), $r['cand']['delta_vs_baseline']['fees']);
        $this->assertSame($r['cand']['delta_vs_baseline']['fees'], $r['cand']['delta_revenue']);
        $this->assertNotEmpty($r['cand']['top_contributors_impact']);
        // the baseline is a fixed schedule: the percentage reference (without cap) is stated next to it
        $this->assertSame('reference percentage, without cap', $r['percentage_reference']['label']);
    }

    public function test_a_minimum_margin_not_reached_is_a_violation_and_never_hidden(): void
    {
        config(['platform.simulated_delivery_cost' => 5.0]);
        $legacy = FeeSimulator::percentageSchedule(0.25);
        $e = (new FeeSimulator($this->data(), 2.0))->evaluate($legacy);
        $this->assertSame(30.0, $e['fees']);
        $this->assertSame(1.0, $e['margin_per_order']); // (30 - 25) / 5
        $this->assertFalse($e['constraints']['meets_constraints']);
        $this->assertSame('min_margin_per_order', $e['constraints']['violations'][0]['constraint']);
    }

    public function test_incompatible_constraints_are_detected(): void
    {
        // average order 24; cap 10% → 2.40 < 3 + 5
        $this->assertTrue((new FeeSimulator($this->data(), 3.0, 0.10))->incompatible());
        $this->assertFalse((new FeeSimulator($this->data(), 3.0, 0.50))->incompatible());
    }

    public function test_a_frozen_month_estimates_the_fixed_part_and_says_so(): void
    {
        $d = $this->data();
        $d->months[] = ['id' => 3, 'month' => '2025-01', 'orders' => 4, 'turnover' => 80.0, 'amounts' => null, 'estimated' => true, 'micro_orders' => 0, 'micro_value' => 0.0];
        $fixed = [['from' => 0.0, 'to' => 15.0, 'value' => 1.0], ['from' => 15.0, 'to' => null, 'value' => 2.0]];
        $e = (new FeeSimulator($d))->evaluate(FeeSimulator::schedule(PlatformFeeSetting::FIXED, $fixed));
        // average order 20 → 2.00 each: 4 × 2
        $this->assertSame(15.0, $e['fees']);
        $this->assertSame(8.0, $e['estimated_fees']);
        $this->assertTrue($e['by_month'][0]['estimated']);
    }

    public function test_the_simulator_gives_the_same_fee_as_the_fee_schedule(): void
    {
        $fixed = [['from' => 0.0, 'to' => 15.0, 'value' => 1.0], ['from' => 15.0, 'to' => null, 'value' => 2.0]];
        $prog = [['from' => 0.0, 'to' => 50.0, 'value' => 0.10], ['from' => 50.0, 'to' => null, 'value' => 0.20]];
        $s = FeeSimulator::schedule(PlatformFeeSetting::COMBINED, $fixed, $prog, 0.5);
        $expected = $s->monthFeeForOrders(100.0, [10.0, 20.0, 70.0]) + $s->monthFeeForOrders(20.0, [8.0, 12.0]);
        $this->assertSame(round($expected, 2), (new FeeSimulator($this->data(), null, 0.5))->evaluate($s)['fees']);
    }

    public function test_the_sensitivity_is_a_hypothesis_not_a_forecast(): void
    {
        $fixed = [['from' => 0.0, 'to' => null, 'value' => 1.0]];
        $r = (new FeeSimulator($this->data()))->sensitivity(FeeSimulator::schedule(PlatformFeeSetting::FIXED, $fixed), 1.0);
        $this->assertSame('hypothetical_scenario_not_a_forecast', $r['kind']);
        $this->assertSame(5.0, $r['fees_before']);
        $this->assertSame(2.0, $r['fees_after']); // the 3 micro-orders (< 15) are gone: 20 and 70 remain
    }

    public function test_months_evaluated_apart_and_merged_give_the_evaluation_of_all_of_them(): void
    {
        $d = $this->data();
        $d->months[] = ['id' => 1, 'month' => '2026-02', 'orders' => 2, 'turnover' => 30.0, 'amounts' => [10.0, 20.0], 'estimated' => false, 'micro_orders' => 1, 'micro_value' => 10.0];
        $fixed = [['from' => 0.0, 'to' => 15.0, 'value' => 1.0], ['from' => 15.0, 'to' => null, 'value' => 2.0]];
        $prog = [['from' => 0.0, 'to' => 25.0, 'value' => 0.10], ['from' => 25.0, 'to' => null, 'value' => 0.20]];
        $s = FeeSimulator::schedule(PlatformFeeSetting::COMBINED, $fixed, $prog, 0.4);
        $sim = new FeeSimulator($d, 0.5, 0.4);
        $all = $sim->evaluate($s);
        $merged = $sim->merge($s, [$sim->evaluate($s, ['2026-01']), $sim->evaluate($s, ['2026-02'])]);
        foreach (['fees', 'orders', 'turnover', 'margin_after_simulated_delivery_cost', 'margin_per_order', 'restaurant_months'] as $k) {
            $this->assertEquals($all[$k], $merged[$k], $k);
        }
        $this->assertEquals($all['constraints'], $merged['constraints']);
        $this->assertEquals($all['by_restaurant'], $merged['by_restaurant']);
        $this->assertEquals($all['micro_orders']['fixed_fee_below_delivery_cost'], $merged['micro_orders']['fixed_fee_below_delivery_cost']);
    }
}
