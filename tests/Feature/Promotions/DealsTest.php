<?php

namespace Tests\Feature\Promotions;

use App\Promotion;
use App\Restaurant;
use App\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// GET /api/deals, the home section «Deals» (§7.1): one card per restaurant with its best offer usable today, at the
// default departure of the place (now, or its opening later today); segment offers only for customers in the segment,
// first; then valid now, larger equivalent percentage, best rated, id. "Now" = Monday 2026-12-07 12:00 (Zurich).
class DealsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-07 12:00', 'Europe/Zurich'));
    }

    /** a restaurant open every day from $opens to $closes (Zurich) */
    private function place(string $name, string $opens = '11:00', string $closes = '23:00'): Restaurant
    {
        $place = Restaurant::where('name', $name)->firstOrFail();
        DB::table('opening_hours')->where('restaurant_id', $place->id)->delete();
        foreach (range(0, 6) as $weekday) {
            DB::table('opening_hours')->insert(['restaurant_id' => $place->id, 'weekday' => $weekday, 'opens_at' => "{$opens}:00", 'closes_at' => "{$closes}:00"]);
        }

        return $place;
    }

    private function promotion(Restaurant $place, array $rules = [], string $status = Promotion::ACTIVE): Promotion
    {
        $promotion = new Promotion(['name' => 'Deal', 'kind' => Promotion::PERCENT, 'scope' => Promotion::ITEMS, 'value' => 10,
            'audience' => Promotion::ALL, 'weekdays' => Promotion::EVERY_DAY, ...$rules]);
        $promotion->restaurant_id = $place->id;
        $promotion->status = $status;
        $promotion->save();

        return $promotion;
    }

    private function deals(): array
    {
        return $this->getJson('/api/deals')->assertOk()->json();
    }

    public function testNoOffersNoSection()
    {
        $this->assertSame([], $this->deals());
    }

    public function testOneCardPerRestaurantInOrder()
    {
        $mc = $this->place("Mc Donald's");
        $cacciatore = $this->place('Il cacciatore', '18:00', '23:00');
        $small = $this->promotion($mc, ['value' => 10]);
        $big = $this->promotion($mc, ['value' => 30]);
        // closed now, opens at 18:00 today: listed after the offers valid now, although larger
        $later = $this->promotion($cacciatore, ['value' => 50]);
        // never listed: paused, run out, ended, outside its hours at the departure
        $this->promotion($mc, ['value' => 80], Promotion::PAUSED);
        $this->promotion($mc, ['value' => 70, 'max_redemptions' => 1])->forceFill(['redemptions_count' => 1])->save();
        $this->promotion($mc, ['value' => 60, 'ends_at' => now()->subMinute()]);
        $this->promotion($mc, ['value' => 60, 'time_from' => '18:00', 'time_to' => '20:00']);

        $deals = $this->deals();
        $this->assertSame([$mc->id, $cacciatore->id], array_column(array_column($deals, 'restaurant'), 'id'));
        $this->assertSame([$big->id, $later->id], array_column(array_column($deals, 'deal'), 'id'));
        $this->assertSame([true, false], array_column(array_column($deals, 'deal'), 'now'));
        $this->assertSame(['id', 'name', 'slug', 'city', 'img', 'price_range', 'average', 'count', 'types'], array_keys($deals[0]['restaurant']));
        $this->assertNotContains($small->id, array_column(array_column($deals, 'deal'), 'id'));
    }

    public function testOnlyOffersUsableToday()
    {
        // opens tomorrow only: its next opening is not today
        $place = Restaurant::where('name', 'Il cacciatore')->firstOrFail();
        DB::table('opening_hours')->where('restaurant_id', $place->id)->delete();
        DB::table('opening_hours')->insert(['restaurant_id' => $place->id, 'weekday' => 1, 'opens_at' => '18:00:00', 'closes_at' => '23:00:00']);
        $this->promotion($place);
        $this->assertSame([], $this->deals());

        // a restaurateur who is banned takes no orders: no deals
        $mc = $this->place("Mc Donald's");
        $this->promotion($mc, ['ends_at' => CarbonImmutable::parse('2026-12-07 21:00', 'Europe/Zurich')]);
        $this->assertTrue($this->deals()[0]['deal']['ends_today']);
        $owner = $mc->user;
        $owner->banned_at = now();
        $owner->save();
        $this->assertSame([], $this->deals());
    }

    public function testSegmentOffersOnlyForTheSegmentAndFirst()
    {
        $mc = $this->place("Mc Donald's");
        $cacciatore = $this->place('Il cacciatore');
        $this->promotion($mc, ['value' => 40]);
        $forNew = $this->promotion($cacciatore, ['value' => 10, 'audience' => 'new']);

        // a guest never sees an offer reserved to a segment
        $this->assertSame([$mc->id], array_column(array_column($this->deals(), 'restaurant'), 'id'));
        // a new customer sees it first, marked "for you"
        $this->actingAs(User::factory()->create());
        $deals = $this->deals();
        $this->assertSame([$forNew->id, true], [$deals[0]['deal']['id'], $deals[0]['deal']['for_you']]);
        $this->assertFalse($deals[1]['deal']['for_you']);
    }

    public function testTheLimit()
    {
        config(['promotions.deals_limit' => 1]);
        $this->promotion($this->place("Mc Donald's"));
        $this->promotion($this->place('Il cacciatore'));
        $this->assertCount(1, $this->deals());
    }

    // the categories come with their names in the language of the request (cookie foodsy_locale)
    public function testCourseNamesInTheLanguageOfTheVisitor()
    {
        $mc = $this->place("Mc Donald's");
        $promotion = $this->promotion($mc);
        $promotion->targets()->createMany([['course' => 'burger', 'excluded' => false], ['course' => 'soft_drink', 'excluded' => true]]);

        $deal = $this->deals()[0]['deal'];
        $this->assertSame(['burger'], $deal['targets']['courses']);
        $this->assertSame(['burger' => 'Burger', 'soft_drink' => 'Soft drink'], $deal['course_names']);
        $it = $this->withCredentials()->withUnencryptedCookie('foodsy_locale', 'it')->getJson('/api/deals')->json('0.deal.course_names');
        $this->assertSame('Bibita', $it['soft_drink']);
    }
}
