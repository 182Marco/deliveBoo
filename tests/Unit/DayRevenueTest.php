<?php

namespace Tests\Unit;

use Database\Seeders\DemoOwnerHistorySeeder;
use PHPUnit\Framework\TestCase;

/** The revenue the demo owner's restaurants aim for every day: between 140 and 420 EUR, very different from one day to the next. */
class DayRevenueTest extends TestCase
{
    private const CFG = ['base' => 225, 'min' => 150, 'max' => 400, 'scale' => 1.0];

    /** @return list<float> */
    private function year(string $name, array $story = []): array
    {
        $out = [];
        for ($d = strtotime('2026-01-01 UTC'); $d < strtotime('2027-01-01 UTC'); $d += 86400) {
            $out[] = DemoOwnerHistorySeeder::dayRevenue($name, $story, gmdate('Y-m-d', $d), 1.0, self::CFG, true, strtotime('2026-12-31 UTC'));
        }

        return $out;
    }

    public function testEveryDayStaysInsideTheBandAndTheMeanIsInTheMiddle()
    {
        foreach (['the garage', 'Burger King', "Mc Donald's", 'Da Gennarino'] as $name) {
            $days = $this->year($name);
            $mean = array_sum($days) / count($days);
            $this->assertGreaterThanOrEqual(150, min($days), $name);
            $this->assertLessThanOrEqual(400, max($days), $name);
            $this->assertGreaterThan(190, $mean, $name);
            $this->assertLessThan(330, $mean, $name);
        }
    }

    public function testDaysDifferALotAndWeekendsSellMore()
    {
        $days = $this->year('Burger King');
        $mean = array_sum($days) / count($days);
        $variance = array_sum(array_map(fn ($v) => ($v - $mean) ** 2, $days)) / count($days);
        $this->assertGreaterThan(0.2, sqrt($variance) / $mean, 'the daily revenue moves');
        $this->assertGreaterThan(80, max($days) - min($days));
        $weekend = $weekday = [];
        foreach ($days as $i => $v) {
            $dow = (int) gmdate('w', strtotime('2026-01-01 UTC') + $i * 86400);
            in_array($dow, [5, 6], true) ? $weekend[] = $v : $weekday[] = $v;
        }
        $this->assertGreaterThan(array_sum($weekday) / count($weekday), array_sum($weekend) / count($weekend));
    }

    public function testAClosedDaySellsNothingAndTheSameDayAlwaysGivesTheSameNumber()
    {
        $this->assertSame(0.0, DemoOwnerHistorySeeder::dayRevenue('x', [], '2026-05-05', 1.0, self::CFG, false));
        $this->assertSame($this->year('the garage'), $this->year('the garage'));
    }
}
