<?php

namespace Tests\Feature\Seeders;

use Database\Seeders\CatalogRestaurantsSeeder;
use Database\Seeders\Support\CatalogPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Some restaurants are open at any hour of the week, the night too (shared test seed and full plan). */
class OpeningHoursCoverageTest extends TestCase
{
    use RefreshDatabase;

    public function testEveryHalfHourOfTheWeekHasOpenRestaurants()
    {
        $rows = DB::table('opening_hours')->get(['restaurant_id', 'weekday', 'opens_at', 'closes_at'])
            ->map(fn ($h) => [(int) $h->restaurant_id, (int) $h->weekday, $this->minutes($h->opens_at), $this->minutes($h->closes_at)])->all();
        $this->assertNotEmpty($rows);
        $restaurants = DB::table('restaurants')->count();

        for ($day = 0; $day < 7; $day++) {
            for ($minute = 0; $minute < 1440; $minute += 30) {
                $open = count($this->openAt($rows, $day, $minute));
                $when = sprintf('day %d at %02d:%02d', $day, intdiv($minute, 60), $minute % 60);
                $this->assertGreaterThan(0, $open, "nothing open on {$when}");
                // at least one place in twenty-five of the whole catalog
                $this->assertGreaterThanOrEqual(0.04, $open / $restaurants, "only {$open} of {$restaurants} open on {$when}");
            }
        }
    }

    public function testThePlanHasBothNightKindsAndIgnoresTheOwners()
    {
        $plan = CatalogPlan::restaurants();
        $kinds = array_count_values(array_filter(array_map(fn ($r) => $r['night'] ?? null, $plan)));
        $this->assertGreaterThanOrEqual(1, $kinds['overnight'] ?? 0);
        $this->assertGreaterThanOrEqual(1, $kinds['late'] ?? 0);

        // the same places, all under one owner and in reverse order: same night service for each
        $owners = CatalogPlan::owners();
        $places = array_merge(...array_map(fn ($o) => $o['restaurants'], $owners));
        $merged = [['email' => 'one@example.test', 'restaurants' => array_reverse(array_map(function ($r) {
            unset($r['night']);

            return $r;
        }, $places))]];
        $assign = new \ReflectionMethod(CatalogPlan::class, 'assignNight');
        $before = array_column($places, 'night', 'name');
        $after = array_column($assign->invoke(null, $merged)[0]['restaurants'], 'night', 'name');
        ksort($before);
        ksort($after);
        $this->assertNotEmpty($before);
        $this->assertSame($before, $after);
    }

    public function testTheFullCatalogHasAShareOfNightPlacesInManyCitiesAndGroups()
    {
        config(['seeding.profile' => 'full']);
        $plan = CatalogPlan::restaurants();
        $night = array_filter($plan, fn ($r) => isset($r['night']));
        $overnight = array_filter($night, fn ($r) => $r['night'] === 'overnight');

        // open all night: at least one place in twenty; until late or all night: at least one in seven
        $this->assertGreaterThanOrEqual(0.05, count($overnight) / count($plan));
        $this->assertGreaterThanOrEqual(1 / 7, count($night) / count($plan));
        // spread over the catalog, not one owner or one city
        $this->assertGreaterThan(5, count(array_unique(array_column($night, 'owner'))));
        $this->assertGreaterThan(5, count(array_unique(array_column($overnight, 'city'))));
        // only casual formats, never bakeries or ice cream shops
        foreach ($night as $r) {
            $this->assertContains($r['segment'], ['fast_food', 'budget', 'street_food']);
            $this->assertNotContains($r['cuisine'], ['bakery', 'pastry', 'brunch', 'gelato']);
        }
    }

    public function testNightPlacesAreOpenEveryNight()
    {
        $hours = fn (string $night) => array_map(
            fn ($h) => [1, $h['weekday'], $this->minutes($h['opens_at']), $this->minutes($h['closes_at'])],
            CatalogRestaurantsSeeder::hours(1, ['name' => 'Night Test', 'cuisine' => 'burger', 'segment' => 'fast_food', 'night' => $night]),
        );

        for ($day = 0; $day < 7; $day++) {
            $this->assertCount(1, $this->openAt($hours('overnight'), $day, 4 * 60), "overnight closed at 04:00 on day {$day}");
            $this->assertCount(1, $this->openAt($hours('late'), $day, 90), "late place closed at 01:30 on day {$day}");
        }
    }

    // restaurants open on a weekday (0 = Monday) at a minute of the day: a service of that day,
    // or the part after midnight of a service of the day before (closes_at <= opens_at)
    private function openAt(array $rows, int $day, int $minute): array
    {
        $open = [];
        foreach ($rows as [$id, $weekday, $opens, $closes]) {
            $overnight = $closes <= $opens;
            if (($weekday === $day && $minute >= $opens && ($overnight || $minute < $closes))
                || ($overnight && $weekday === ($day + 6) % 7 && $minute < $closes)) {
                $open[$id] = true;
            }
        }

        return $open;
    }

    private function minutes(string $time): int
    {
        [$h, $m] = explode(':', $time);

        return (int) $h * 60 + (int) $m;
    }
}
