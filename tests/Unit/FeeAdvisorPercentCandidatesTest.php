<?php

namespace Tests\Unit;

use App\Platform\FeeAdvisor;
use Tests\TestCase;

/** The percentage candidates of the Advisor follow the saved rate (PIANO_FEE_UX I7): deterministic, around the rate, bounded. */
class FeeAdvisorPercentCandidatesTest extends TestCase
{
    public function test_the_saved_rate_is_one_of_the_candidates(): void
    {
        $rates = array_column(FeeAdvisor::percentCandidates(0.15), 'rate');
        $this->assertContains(0.15, $rates);
    }

    public function test_the_candidates_are_below_and_above_the_saved_rate(): void
    {
        $rates = array_column(FeeAdvisor::percentCandidates(0.15), 'rate');
        $this->assertTrue(min($rates) < 0.15);
        $this->assertTrue(max($rates) > 0.15);
    }

    public function test_the_candidates_are_sorted_unique_and_in_range(): void
    {
        $rates = array_column(FeeAdvisor::percentCandidates(0.9), 'rate');
        $this->assertSame($rates, array_values(array_unique($rates)));
        $this->assertSame($rates, collect($rates)->sort()->values()->all());
        $this->assertLessThanOrEqual(1.0, max($rates));
        $this->assertGreaterThan(0.0, min($rates));
    }

    public function test_the_same_saved_rate_always_gives_the_same_candidates(): void
    {
        $this->assertSame(FeeAdvisor::percentCandidates(0.25), FeeAdvisor::percentCandidates(0.25));
    }

    public function test_every_candidate_is_a_legacy_percentage_with_no_brackets(): void
    {
        foreach (FeeAdvisor::percentCandidates(0.20) as $c) {
            $this->assertSame('legacy', $c['model']);
            $this->assertSame([], $c['fixed']);
            $this->assertSame([], $c['progressive']);
        }
    }
}
