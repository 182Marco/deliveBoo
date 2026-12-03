<?php

namespace Tests\Feature\Api;

use App\Order;
use App\Payments\FakeGateway;
use App\Plate;
use App\Restaurant;
use App\Restaurants\OpeningSchedule;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Opening hours on the site (.claude/plans/PIANO_PARTENZA_ORDINI.md): Restaurant::openAt, App\Restaurants\OpeningSchedule,
 * "closed" on the restaurant page, departure times of the bag and the departure saved on the order.
 */
class OpeningScheduleTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    // local time of the service area (weekday 0 = Monday in opening_hours)
    private function at(string $localTime): Carbon
    {
        return Carbon::parse($localTime, Restaurant::TIMEZONE);
    }

    private function nowIs(string $localTime): void
    {
        Carbon::setTestNow($this->at($localTime));
        CarbonImmutable::setTestNow($this->at($localTime));
    }

    private function openIds(string $localTime): array
    {
        return Restaurant::openAt($this->at($localTime))->orderBy('id')->pluck('id')->all();
    }

    // one restaurant with orderable plates and only the given services
    private function restaurantWith(array $services): Restaurant
    {
        $rest = Restaurant::where('name', "Mc Donald's")->firstOrFail();
        DB::table('opening_hours')->where('restaurant_id', $rest->id)->delete();
        DB::table('opening_hours')->insert(array_map(fn ($s) => ['restaurant_id' => $rest->id, 'weekday' => $s[0], 'opens_at' => $s[1], 'closes_at' => $s[2]], $services));

        return $rest->fresh();
    }

    private function order(Restaurant $rest, array $overrides = []): array
    {
        return [
            'restaurant_id' => $rest->id,
            'customer_name' => 'Mario',
            'customer_lastName' => 'Rossi',
            'customer_email' => 'mario.rossi@example.com',
            'customer_phone' => '0791234567',
            'customer_address' => 'Langstrasse 1',
            'plates' => Plate::where('restaurant_id', $rest->id)->get()->filter->isOrderable()->take(2)->pluck('id')->values()->all(),
            'payment_nonce' => FakeGateway::VALID_NONCE,
            ...$overrides,
        ];
    }

    public function testOpenAtAndTheScheduleFollowTheServicesAndTheirPartAfterMidnight()
    {
        [$allNight, $evening, $sundayLate] = Restaurant::orderBy('id')->take(3)->pluck('id')->all();
        DB::table('opening_hours')->delete();
        DB::table('opening_hours')->insert([
            ['restaurant_id' => $allNight, 'weekday' => 0, 'opens_at' => '11:00', 'closes_at' => '07:00'],
            ['restaurant_id' => $evening, 'weekday' => 0, 'opens_at' => '11:00', 'closes_at' => '23:00'],
            ['restaurant_id' => $sundayLate, 'weekday' => 6, 'opens_at' => '18:00', 'closes_at' => '02:00'],
        ]);
        $schedules = Restaurant::with('openingHours')->whereIn('id', [$allNight, $evening, $sundayLate])->get()
            ->mapWithKeys(fn (Restaurant $r) => [$r->id => OpeningSchedule::of($r)]);

        // 2026-11-23 is a Monday, 2026-11-22 a Sunday
        $cases = [
            '2026-11-23 01:30' => [$sundayLate],   // Sunday late service goes on after midnight
            '2026-11-23 02:00' => [],              // closing time is excluded
            '2026-11-23 10:59' => [],
            '2026-11-23 11:00' => [$allNight, $evening], // opening time is included
            '2026-11-23 23:00' => [$allNight],
            '2026-11-24 06:59' => [$allNight],     // Monday all-night service on Tuesday morning
            '2026-11-24 07:00' => [],
            '2026-11-22 18:00' => [$sundayLate],
        ];
        foreach ($cases as $time => $open) {
            $this->assertSame($open, $this->openIds($time), "scope at {$time}");
            $inMemory = $schedules->filter(fn (OpeningSchedule $s) => $s->isOpenAt($this->at($time)))->keys()->sort()->values()->all();
            $this->assertSame($open, $inMemory, "OpeningSchedule at {$time}");
        }
    }

    public function testTheTimeIsTheOneOfZurichNotUtc()
    {
        $rest = Restaurant::orderBy('id')->value('id');
        DB::table('opening_hours')->delete();
        DB::table('opening_hours')->insert(['restaurant_id' => $rest, 'weekday' => 0, 'opens_at' => '11:00', 'closes_at' => '12:00']);

        // 10:30 UTC = 11:30 in Zurich (winter time)
        $this->assertSame([$rest], Restaurant::openAt(Carbon::parse('2026-11-23 10:30', 'UTC'))->pluck('id')->all());
        $this->assertSame([], Restaurant::openAt(Carbon::parse('2026-11-23 11:30', 'UTC'))->pluck('id')->all());
    }

    public function testNextOpeningAndSlotsOnAQuarterHourGridWithinSevenDays()
    {
        // Monday and Wednesday 18:00–20:00, Friday 22:00–01:00
        $hours = new OpeningSchedule([
            ['weekday' => 0, 'opens_at' => '18:00:00', 'closes_at' => '20:00:00'],
            ['weekday' => 2, 'opens_at' => '18:00:00', 'closes_at' => '20:00:00'],
            ['weekday' => 4, 'opens_at' => '22:00:00', 'closes_at' => '01:00:00'],
        ]);
        $now = CarbonImmutable::instance($this->at('2026-11-23 19:07')); // Monday, open

        $this->assertTrue($hours->nextOpening($now)->equalTo($now));
        $this->assertSame('2026-11-25 18:00', $hours->nextOpening($this->at('2026-11-23 20:00'))->setTimezone(Restaurant::TIMEZONE)->format('Y-m-d H:i'));

        $days = $hours->departureSlots($now);
        // every day from today to 7 days ahead, closed days without slots
        $this->assertSame(['2026-11-23', '2026-11-24', '2026-11-25', '2026-11-26', '2026-11-27', '2026-11-28', '2026-11-29', '2026-11-30'], array_column($days, 'date'));
        $this->assertSame([[], [], []], [$days[1]['slots'], $days[3]['slots'], $days[6]['slots']]);
        $this->assertSame(['19:15', '19:30', '19:45'], array_column($days[0]['slots'], 'time'), 'only future quarters, closing excluded');
        $this->assertSame('2026-11-23T18:15:00Z', $days[0]['slots'][0]['at']);
        $this->assertCount(8, $days[2]['slots']);
        $this->assertSame(['22:00', '22:15', '22:30', '22:45', '23:00', '23:15', '23:30', '23:45'], array_column($days[4]['slots'], 'time'));
        $this->assertSame(['00:00', '00:15', '00:30', '00:45'], array_column($days[5]['slots'], 'time'), 'after midnight on the next local day');
        // a week later: Monday until 19:07 at most
        $this->assertSame(['18:00', '18:15', '18:30', '18:45', '19:00'], array_column($days[7]['slots'], 'time'));

        $this->assertTrue((new OpeningSchedule([]))->isOpenAt($now), 'no hours declared = never closed');
    }

    public function testTheRestaurantPageSaysWhetherItIsOpen()
    {
        $rest = $this->restaurantWith([[0, '18:00', '22:00']]);

        $this->nowIs('2026-11-23 12:00');
        $this->getJson("/api/restaurantsMenu/{$rest->slug}")->assertOk()
            ->assertJsonPath('opening.open', false)
            ->assertJsonPath('opening.next_opening', '2026-11-23T17:00:00Z')
            ->assertJsonPath('opening.timezone', 'Europe/Zurich');

        $this->nowIs('2026-11-23 19:00');
        $this->getJson("/api/restaurantsMenu/{$rest->slug}")->assertOk()
            ->assertJsonPath('opening.open', true)
            ->assertJsonPath('opening.next_opening', null);
    }

    public function testDeparturesListTheBookableTimes()
    {
        $rest = $this->restaurantWith([[0, '18:00', '19:00']]);
        $this->nowIs('2026-11-23 12:00');

        $response = $this->getJson("/api/restaurants/{$rest->slug}/departures")->assertOk()
            ->assertJsonPath('open', false)
            ->assertJsonPath('next_opening', '2026-11-23T17:00:00Z')
            ->assertJsonStructure(['open', 'next_opening', 'timezone', 'days' => [['date', 'slots' => [['at', 'time']]]]]);
        $this->assertCount(8, $response->json('days'));
        $this->assertSame(['18:00', '18:15', '18:30', '18:45'], array_column($response->json('days.0.slots'), 'time'));
        $this->assertSame([], $response->json('days.7.slots'), 'next Monday 18:00 is past the 7 days');

        $this->getJson('/api/restaurants/no-such-place/departures')->assertNotFound();
    }

    public function testAnOrderToAnOpenRestaurantLeavesAtOnce()
    {
        Mail::fake();
        $rest = $this->restaurantWith([[0, '11:00', '23:00']]);
        $this->nowIs('2026-11-23 12:00');

        $this->postJson('/api/orders', $this->order($rest))->assertOk()
            ->assertJsonPath('status', Order::PAID)->assertJsonPath('scheduled_for', null);
        $this->assertNull(Order::latest('id')->first()->scheduled_for);
    }

    public function testAnOrderToAClosedRestaurantLeavesAtTheOpening()
    {
        Mail::fake();
        $rest = $this->restaurantWith([[1, '11:00', '23:00']]);
        $this->nowIs('2026-11-23 12:00'); // Monday, open on Tuesday

        $this->postJson('/api/orders', $this->order($rest))->assertOk()
            ->assertJsonPath('status', Order::PAID)->assertJsonPath('scheduled_for', '2026-11-24T10:00:00Z');
        $this->assertSame('2026-11-24 11:00', Order::latest('id')->first()->scheduled_for->setTimezone(Restaurant::TIMEZONE)->format('Y-m-d H:i'));
    }

    public function testAChosenDepartureMustBeOpenAndWithinSevenDays()
    {
        Mail::fake();
        $rest = $this->restaurantWith([[0, '11:00', '23:00'], [3, '18:00', '22:00']]);
        $this->nowIs('2026-11-23 12:00');
        $count = Order::count();

        // Thursday 20:15
        $this->postJson('/api/orders', $this->order($rest, ['scheduled_for' => '2026-11-26T19:15:00Z']))->assertOk()
            ->assertJsonPath('status', Order::PAID)->assertJsonPath('scheduled_for', '2026-11-26T19:15:00Z');

        // Thursday 10:00 is closed, next Thursday is too far, garbage is no date: nothing charged
        foreach (['2026-11-26T09:00:00Z', '2026-12-03T19:15:00Z', 'tomorrow-ish'] as $bad) {
            $this->postJson('/api/orders', $this->order($rest, ['scheduled_for' => $bad]))->assertOk()
                ->assertJsonStructure(['errors' => ['scheduled_for']]);
        }
        $this->assertSame($count + 1, Order::count());

        // a chosen time already gone while paying = as soon as possible
        $this->postJson('/api/orders', $this->order($rest, ['scheduled_for' => '2026-11-23T10:30:00Z']))->assertOk()
            ->assertJsonPath('status', Order::PAID)->assertJsonPath('scheduled_for', null);
    }
}
