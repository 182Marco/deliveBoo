<?php

namespace Tests\Feature\Promotions;

use App\Restaurants\OpeningSchedule;
use Carbon\CarbonImmutable;
use Tests\TestCase;

// The moment the promotions are evaluated on (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §2.2) and the departure rule
// of the orders it comes from. Hours are on the clock of Zurich: Monday (weekday 0) to Friday 11:00-22:00. No database.
class ServedAtTest extends TestCase
{
    private function schedule(): OpeningSchedule
    {
        return new OpeningSchedule(array_map(fn ($weekday) => ['weekday' => $weekday, 'opens_at' => '11:00:00', 'closes_at' => '22:00:00'], [0, 1, 2, 3, 4]));
    }

    private function at(string $local): CarbonImmutable
    {
        return CarbonImmutable::parse($local, 'Europe/Zurich')->utc();
    }

    public function testAnOrderPlacedWhileOpenLeavesAtOnce()
    {
        $now = $this->at('2026-12-16 12:00'); // a Wednesday

        $this->assertNull($this->schedule()->departure(null, $now));
        $this->assertEquals($now, $this->schedule()->servedAt(null, $now));
    }

    public function testAnOrderPlacedWhileClosedLeavesAtTheNextOpening()
    {
        $now = $this->at('2026-12-19 15:00'); // a Saturday: closed

        $this->assertEquals($this->at('2026-12-21 11:00'), $this->schedule()->departure(null, $now));
        $this->assertEquals($this->at('2026-12-21 11:00'), $this->schedule()->servedAt(null, $now));
    }

    public function testAValidChosenTimeIsTheServedMomentRoundedToTheMinute()
    {
        $now = $this->at('2026-12-16 12:00');
        $chosen = $this->at('2026-12-17 18:30')->addSeconds(40)->toIso8601ZuluString();

        $this->assertEquals($this->at('2026-12-17 18:30'), $this->schedule()->servedAt($chosen, $now));
        $this->assertEquals($this->at('2026-12-17 18:30'), $this->schedule()->departure($chosen, $now));
    }

    public function testAChosenTimeWhileClosedOrTooFarIsRefusedByTheOrderButIgnoredByTheBag()
    {
        $now = $this->at('2026-12-16 12:00');
        $closed = $this->at('2026-12-17 23:00')->toIso8601ZuluString();
        $tooFar = $this->at('2026-12-30 12:00')->toIso8601ZuluString();

        foreach ([$closed, $tooFar] as $chosen) {
            $this->assertFalse($this->schedule()->departure($chosen, $now), 'the payment refuses it');
            $this->assertEquals($now, $this->schedule()->servedAt($chosen, $now), 'the bag uses the default');
        }
    }

    public function testAChosenTimeAlreadyGoneIsTheDefault()
    {
        $now = $this->at('2026-12-16 12:00');
        $gone = $this->at('2026-12-16 11:30')->toIso8601ZuluString();

        $this->assertNull($this->schedule()->departure($gone, $now));
        $this->assertEquals($now, $this->schedule()->servedAt($gone, $now));
    }

    public function testARestaurantWithoutHoursIsAlwaysOpen()
    {
        $now = $this->at('2026-12-19 03:00');

        $this->assertEquals($now, (new OpeningSchedule([]))->servedAt(null, $now));
    }
}
