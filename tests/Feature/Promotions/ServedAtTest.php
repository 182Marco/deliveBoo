<?php

namespace Tests\Feature\Promotions;

use App\Plate;
use App\Promotion;
use App\Promotions\Customer;
use App\Promotions\PromotionEngine;
use App\Restaurant;
use App\Restaurants\OpeningSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

// served_at (§2.2): the promotions are evaluated on the departure the server computes (OpeningSchedule::servedAt),
// never on a time sent by the browser as such. A place open 11:00–14:00 and 18:00–23:00 every day (Zurich).
// "Now" is Monday 2026-12-07 10:00 in Zurich (closed, opens at 11:00).
class ServedAtTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $restaurant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00', 'Europe/Zurich'));
        $this->restaurant = (new Restaurant)->forceFill(['id' => 900]);
        $services = [];
        foreach (range(0, 6) as $weekday) {
            $services[] = (object) ['weekday' => $weekday, 'opens_at' => '11:00:00', 'closes_at' => '14:00:00'];
            $services[] = (object) ['weekday' => $weekday, 'opens_at' => '18:00:00', 'closes_at' => '23:00:00'];
        }
        $this->restaurant->setRelation('openingHours', new Collection($services));
    }

    private function zurich(string $time): string
    {
        return CarbonImmutable::parse($time, 'Europe/Zurich')->utc()->toIso8601ZuluString();
    }

    private function servedAt(?string $chosen): CarbonImmutable|false
    {
        return OpeningSchedule::servedAt($this->restaurant, $chosen, now());
    }

    public function testTheDepartureTheServerAccepts()
    {
        // closed now: the next opening
        $this->assertSame($this->zurich('2026-12-07 11:00'), $this->servedAt(null)->toIso8601ZuluString());
        // open now: now
        $this->travelTo(CarbonImmutable::parse('2026-12-07 12:10:30', 'Europe/Zurich'));
        $this->assertSame($this->zurich('2026-12-07 12:10:30'), $this->servedAt(null)->toIso8601ZuluString());
        // a valid choice, rounded down to the minute
        $this->assertSame($this->zurich('2026-12-07 19:30'), $this->servedAt(CarbonImmutable::parse('2026-12-07 19:30:45', 'Europe/Zurich')->toIso8601String())->toIso8601ZuluString());
        // refused: closed at that time, beyond 7 days
        $this->assertFalse($this->servedAt($this->zurich('2026-12-07 15:00')));
        $this->assertFalse($this->servedAt($this->zurich('2026-12-15 12:00')));
        // already gone (it was valid when chosen): the default departure, not an error
        $this->assertSame($this->zurich('2026-12-07 12:10:30'), $this->servedAt($this->zurich('2026-12-07 11:30'))->toIso8601ZuluString());
    }

    public function testAHappyHourCountsOnTheDepartureNotOnThePayment()
    {
        $plate = (new Plate)->forceFill(['id' => 1, 'price' => 10, 'course' => 'main', 'restaurant_id' => 900]);
        $happy = (new Promotion)->forceFill(['id' => 1, 'restaurant_id' => 900, 'name' => 'Happy hour', 'kind' => Promotion::PERCENT,
            'scope' => Promotion::ITEMS, 'value' => 20, 'audience' => Promotion::ALL, 'weekdays' => Promotion::EVERY_DAY,
            'time_from' => '18:00', 'time_to' => '20:00', 'status' => Promotion::ACTIVE, 'redemptions_count' => 0, 'discount_total' => 0]);
        $happy->setRelation('targets', new Collection);
        $quote = fn (?string $chosen) => PromotionEngine::quote($this->restaurant, [PromotionEngine::line('l1', $plate, 1, 10)],
            $this->servedAt($chosen) ?: $this->servedAt(null), Customer::guest(), now(), new Collection([$happy]));

        // paid at 10:00, leaves at 11:00 (next opening): outside the happy hour
        $this->assertSame(0, $quote(null)->discount());
        // scheduled at 18:30: inside, although paid in the morning
        $this->assertSame(200, $quote($this->zurich('2026-12-07 18:30'))->discount());
        $this->assertSame($this->zurich('2026-12-07 18:30'), $quote($this->zurich('2026-12-07 18:30'))->toArray()['served_at']);
        // a tampered time (closed, or beyond 7 days) is ignored in the bag: the default departure
        $this->assertSame(0, $quote($this->zurich('2026-12-07 16:00'))->discount());
        $this->assertSame(0, $quote($this->zurich('2026-12-20 18:30'))->discount());

        // paused in the meantime: no discount at any departure
        $happy->status = Promotion::PAUSED;
        $this->assertSame(0, $quote($this->zurich('2026-12-07 18:30'))->discount());
    }

    public function testAPromotionEndingBeforeTheDepartureSaysSo()
    {
        $plate = (new Plate)->forceFill(['id' => 1, 'price' => 10, 'course' => 'main', 'restaurant_id' => 900]);
        $ending = (new Promotion)->forceFill(['id' => 2, 'restaurant_id' => 900, 'name' => 'Last day', 'kind' => Promotion::PERCENT,
            'scope' => Promotion::ITEMS, 'value' => 10, 'audience' => Promotion::ALL, 'weekdays' => Promotion::EVERY_DAY,
            'ends_at' => CarbonImmutable::parse('2026-12-07 23:00', 'Europe/Zurich')->utc(), 'status' => Promotion::ACTIVE,
            'redemptions_count' => 0, 'discount_total' => 0]);
        $ending->setRelation('targets', new Collection);

        $quote = PromotionEngine::quote($this->restaurant, [PromotionEngine::line('l1', $plate, 1, 10)],
            $this->servedAt($this->zurich('2026-12-08 12:00')), Customer::guest(), now(), new Collection([$ending]));

        $this->assertSame(0, $quote->discount());
        $this->assertSame('expires_before_departure', $quote->hints[0]['code']);
    }

    public function testTheLiveScopeOnTheDatabase()
    {
        $restaurant = Restaurant::whereHas('plates')->orderBy('id')->firstOrFail();
        $make = function (array $values) use ($restaurant) {
            $p = $restaurant->promotions()->make(['name' => 'x', 'kind' => Promotion::PERCENT, 'scope' => Promotion::ITEMS, 'value' => 10] + $values);
            $p->status = $values['status'] ?? Promotion::ACTIVE;
            $p->forceFill(array_intersect_key($values, array_flip(['redemptions_count', 'discount_total'])))->save();

            return $p->id;
        };
        $live = $make([]);
        $make(['status' => Promotion::PAUSED]);
        $make(['starts_at' => now()->addDay()]);
        $make(['ends_at' => now()]);
        $make(['max_redemptions' => 2, 'redemptions_count' => 2]);
        $make(['budget' => 10, 'discount_total' => 10]);
        $withRoom = $make(['budget' => 10, 'discount_total' => 9.5, 'ends_at' => now()->addHour()]);
        $deleted = $make([]);
        Promotion::find($deleted)->delete();

        $this->assertSame([$live, $withRoom], Promotion::liveAt(now())->where('restaurant_id', $restaurant->id)->orderBy('id')->pluck('id')->all());
    }
}
