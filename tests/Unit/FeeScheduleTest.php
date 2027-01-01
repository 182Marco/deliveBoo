<?php

namespace Tests\Unit;

use App\Platform\FeeSchedule;
use App\PlatformFeeSetting;
use PHPUnit\Framework\TestCase;

class FeeScheduleTest extends TestCase
{
    private const FIXED = [
        ['from' => 0.0, 'to' => 15.0, 'value' => 1.5],
        ['from' => 15.0, 'to' => 30.0, 'value' => 1.0],
        ['from' => 30.0, 'to' => null, 'value' => 0.5],
    ];

    private const PROGRESSIVE = [
        ['from' => 0.0, 'to' => 1000.0, 'value' => 0.10],
        ['from' => 1000.0, 'to' => 3000.0, 'value' => 0.20],
        ['from' => 3000.0, 'to' => null, 'value' => 0.30],
    ];

    private function schedule(string $model, ?float $cap = null, array $fixed = self::FIXED, array $progressive = self::PROGRESSIVE): FeeSchedule
    {
        return new FeeSchedule($model, $fixed, $progressive, $cap, null, 0.25);
    }

    public function testFixedFeeBoundariesIncludeTheLowerLimitAndExcludeTheUpper()
    {
        $s = $this->schedule(PlatformFeeSetting::FIXED);
        $this->assertSame(1.5, $s->fixedFor(0.0));
        $this->assertSame(1.5, $s->fixedFor(14.99));
        $this->assertSame(1.0, $s->fixedFor(15.0));
        $this->assertSame(1.0, $s->fixedFor(29.99));
        $this->assertSame(0.5, $s->fixedFor(30.0));
        $this->assertSame(0.5, $s->fixedFor(999.0));
    }

    public function testProgressiveRatesApplyOnlyToThePartInsideEachBracket()
    {
        $s = $this->schedule(PlatformFeeSetting::PROGRESSIVE);
        $this->assertSame(0.0, $s->progressiveFor(0.0));
        $this->assertSame(50.0, $s->progressiveFor(500.0));             // 500 × 10%
        $this->assertSame(100.0, $s->progressiveFor(1000.0));           // exactly the edge: 1000 × 10%
        $this->assertSame(120.0, $s->progressiveFor(1100.0));           // 100 + 100 × 20%
        $this->assertSame(500.0, $s->progressiveFor(3000.0));           // 100 + 2000 × 20%
        $this->assertSame(530.0, $s->progressiveFor(3100.0));           // 500 + 100 × 30%
    }

    public function testCombinedIsFixedPlusProgressive()
    {
        $s = $this->schedule(PlatformFeeSetting::COMBINED);
        // 3 orders (10 → 1.5, 20 → 1.0, 40 → 0.5) = 3.0 fixed; turnover 70 → progressive 7.0
        $this->assertSame(10.0, $s->monthFeeForOrders(70.0, [10, 20, 40]));
    }

    public function testCapIsAppliedAfterSummingFixedAndProgressive()
    {
        $s = $this->schedule(PlatformFeeSetting::COMBINED, 0.10);
        // fixed 3.0 + progressive 7.0 = 10.0 on 70 turnover = 14.3%: cut to 10% = 7.0
        $this->assertSame(7.0, $s->monthFeeForOrders(70.0, [10, 20, 40]));
        $this->assertTrue($s->exceedsCap(10.0, 70.0));
        $this->assertFalse($s->exceedsCap(7.0, 70.0));
        // no cap: the full amount
        $this->assertSame(10.0, $this->schedule(PlatformFeeSetting::COMBINED)->monthFeeForOrders(70.0, [10, 20, 40]));
    }

    public function testThePercentageIsTheRateAndTheCapAppliesToIt()
    {
        // PIANO_FEE_UX §00.1: the cap is one rule for every model, the percentage one included
        $uncapped = $this->schedule(PlatformFeeSetting::LEGACY);
        $this->assertSame(25.0, $uncapped->monthFee(100.0));

        $s = $this->schedule(PlatformFeeSetting::LEGACY, 0.05);
        $this->assertSame(5.0, $s->monthFee(100.0)); // min(25, 5% of 100)
        $this->assertTrue($s->exceedsCap(25.0, 100.0));
        $this->assertFalse($s->exceedsCap(5.0, 100.0));
    }

    public function testInvalidOrEmptyConfigurationFallsBackToLegacy()
    {
        $empty = $this->schedule(PlatformFeeSetting::COMBINED, null, [], []);
        $this->assertSame(PlatformFeeSetting::LEGACY, $empty->effectiveModel());
        $this->assertTrue($empty->isFallback());
        $this->assertSame(25.0, $empty->monthFee(100.0));

        $gap = $this->schedule(PlatformFeeSetting::PROGRESSIVE, null, self::FIXED, [
            ['from' => 0.0, 'to' => 100.0, 'value' => 0.1], ['from' => 200.0, 'to' => null, 'value' => 0.2],
        ]);
        $this->assertSame(PlatformFeeSetting::LEGACY, $gap->effectiveModel());

        $badCap = $this->schedule(PlatformFeeSetting::FIXED, 1.5);
        $this->assertSame(PlatformFeeSetting::LEGACY, $badCap->effectiveModel());
    }

    public function testBracketValidation()
    {
        $this->assertSame([], FeeSchedule::validateBrackets(self::PROGRESSIVE, true));
        $this->assertSame(['empty'], FeeSchedule::validateBrackets([], true));
        $this->assertContains('first_from_not_zero', FeeSchedule::validateBrackets([['from' => 5.0, 'to' => null, 'value' => 0.1]], true));
        $this->assertContains('gap', FeeSchedule::validateBrackets([['from' => 0.0, 'to' => 10.0, 'value' => 1.0], ['from' => 20.0, 'to' => null, 'value' => 1.0]], false));
        $this->assertContains('overlap', FeeSchedule::validateBrackets([['from' => 0.0, 'to' => 30.0, 'value' => 1.0], ['from' => 20.0, 'to' => null, 'value' => 1.0]], false));
        $this->assertContains('last_has_limit', FeeSchedule::validateBrackets([['from' => 0.0, 'to' => 30.0, 'value' => 1.0]], false));
        $this->assertContains('value_out_of_range', FeeSchedule::validateBrackets([['from' => 0.0, 'to' => null, 'value' => 1.5]], true));
        $this->assertSame(['cap_out_of_range'], FeeSchedule::validateConstraints(0.0, null));
        $this->assertSame(['margin_negative'], FeeSchedule::validateConstraints(null, -1.0));
    }

    public function testIncompatibleConstraints()
    {
        // 10% of an average order of 20 = 2.00 per order, but the margin needs 1.00 + 5.00 delivery
        $this->assertTrue(FeeSchedule::incompatible(0.10, 1.0, 20.0, 5.0));
        $this->assertFalse(FeeSchedule::incompatible(0.40, 1.0, 20.0, 5.0));
        $this->assertFalse(FeeSchedule::incompatible(null, 1.0, 20.0, 5.0));
    }

    public function testVersionChangesWithAnyBracket()
    {
        $a = $this->schedule(PlatformFeeSetting::FIXED);
        $b = $this->schedule(PlatformFeeSetting::FIXED, null, [['from' => 0.0, 'to' => null, 'value' => 1.0]]);
        $this->assertNotSame($a->version(), $b->version());
        $this->assertSame($a->version(), $this->schedule(PlatformFeeSetting::FIXED)->version());
    }
}
