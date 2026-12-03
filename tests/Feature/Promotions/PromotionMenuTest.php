<?php

namespace Tests\Feature\Promotions;

use App\Promotion;
use App\PromotionRedemption;
use App\Restaurant;
use App\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// The restaurant page and the restaurant cards with the promotions (§7.2): "promotions" of the place (locked,
// for_you, applies at the departure "at"), "promo" of every dish of the page (menu price of one plain portion,
// computed by the engine) and the "deal" of the cards in the lists. Mc Donald's is open 11:00–14:00 and 18:00–23:00
// every day (Zurich); "now" = Monday 2026-12-07 12:00.
class PromotionMenuTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $place;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-07 12:00', 'Europe/Zurich'));
        $this->place = Restaurant::where('name', "Mc Donald's")->firstOrFail();
        DB::table('opening_hours')->where('restaurant_id', $this->place->id)->delete();
        foreach (range(0, 6) as $weekday) {
            DB::table('opening_hours')->insert([
                ['restaurant_id' => $this->place->id, 'weekday' => $weekday, 'opens_at' => '11:00:00', 'closes_at' => '14:00:00'],
                ['restaurant_id' => $this->place->id, 'weekday' => $weekday, 'opens_at' => '18:00:00', 'closes_at' => '23:00:00'],
            ]);
        }
    }

    private function promotion(array $rules = []): Promotion
    {
        $promotion = new Promotion(['name' => 'Twenty', 'kind' => Promotion::PERCENT, 'scope' => Promotion::ITEMS, 'value' => 20,
            'audience' => Promotion::ALL, 'weekdays' => Promotion::EVERY_DAY, ...$rules]);
        $promotion->restaurant_id = $this->place->id;
        $promotion->status = Promotion::ACTIVE;
        $promotion->save();

        return $promotion;
    }

    private function menu(string $query = ''): \Illuminate\Testing\TestResponse
    {
        return $this->getJson("/api/restaurantsMenu/{$this->place->slug}{$query}")->assertOk();
    }

    private function zurich(string $time): string
    {
        return CarbonImmutable::parse($time, 'Europe/Zurich')->utc()->toIso8601ZuluString();
    }

    public function testWithoutPromotionsNothingChanges()
    {
        $menu = $this->menu()->assertJsonPath('promotions', [])->json();
        $this->assertNull($menu['menu']['data'][0]['promo']);
        $this->assertSame($this->zurich('2026-12-07 12:00'), $menu['served_at']);
    }

    public function testTheMenuPriceOfEveryDish()
    {
        $promotion = $this->promotion();
        $menu = $this->menu()->json();
        foreach ($menu['menu']['data'] as $plate) {
            $this->assertSame($promotion->id, $plate['promo']['promotion_id']);
            $this->assertEqualsWithDelta(round($plate['price'] * 0.8, 2), $plate['promo']['price'], 0.011);
            $this->assertFalse($plate['promo']['conditional']);
        }
        $this->assertSame([[
            'id' => $promotion->id, 'name' => 'Twenty', 'kind' => 'percent', 'scope' => 'items', 'value' => 20, 'percent' => 20,
            'audience' => 'all', 'min_subtotal' => null, 'min_items' => null, 'stackable' => false,
            'targets' => ['plates' => [], 'courses' => [], 'excluded_plates' => [], 'excluded_courses' => []], 'course_names' => [],
            'starts_at' => null, 'ends_at' => null, 'weekdays' => 127, 'time_from' => null, 'time_to' => null, 'ends_today' => false,
            'locked' => false, 'for_you' => false, 'applies' => true,
        ]], $menu['promotions']);
    }

    public function testTargetsConditionsAndOrderPromotions()
    {
        $first = $this->menu()->json('menu.data.0');
        $promotion = $this->promotion(['min_subtotal' => 25]);
        $promotion->targets()->forceCreate(['plate_id' => $first['id'], 'course' => null, 'excluded' => false]);
        $this->promotion(['kind' => Promotion::AMOUNT_OFF, 'scope' => Promotion::ORDER, 'value' => 5]);

        $menu = $this->menu()->json();
        $this->assertTrue($menu['menu']['data'][0]['promo']['conditional']);
        $this->assertNull($menu['menu']['data'][1]['promo']);
        // an order promotion is listed for the strip but never changes a dish price
        $this->assertSame(['items', 'order'], array_column($menu['promotions'], 'scope'));
        $this->assertSame([$first['id']], $menu['promotions'][0]['targets']['plates']);
        $this->assertSame(17, $menu['promotions'][1]['percent']);
    }

    public function testTheDepartureDecidesTheHappyHour()
    {
        $this->promotion(['time_from' => '18:00', 'time_to' => '20:00']);

        $this->menu()->assertJsonPath('promotions.0.applies', false)->assertJsonPath('menu.data.0.promo', null);
        $this->menu('?at=' . urlencode($this->zurich('2026-12-07 18:30')))
            ->assertJsonPath('promotions.0.applies', true)->assertJsonPath('served_at', $this->zurich('2026-12-07 18:30'));
        $this->assertNotNull($this->menu('?at=' . urlencode($this->zurich('2026-12-07 18:30')))->json('menu.data.0.promo'));
        // refused: the default departure
        $this->menu('?at=' . urlencode($this->zurich('2026-12-07 16:00')))->assertJsonPath('served_at', $this->zurich('2026-12-07 12:00'));
    }

    public function testSegmentPromotionsAreLockedForOthers()
    {
        $promotion = $this->promotion(['audience' => 'new', 'max_per_customer' => 1]);

        // a guest sees it locked, without the price
        $this->menu()->assertJsonPath('promotions.0.locked', true)->assertJsonPath('menu.data.0.promo', null);
        // a new customer: unlocked and "for you"
        $customer = User::factory()->create();
        $this->actingAs($customer);
        $this->menu()->assertJsonPath('promotions.0.locked', false)->assertJsonPath('promotions.0.for_you', true)
            ->assertJsonPath('menu.data.0.promo.promotion_id', $promotion->id);

        // used up by this customer: no longer shown
        $order = DB::table('orders')->insertGetId(['restaurant_id' => $this->place->id, 'user_id' => $customer->id, 'price' => 8,
            'status' => 'pending', 'customer_name' => 'A', 'customer_lastName' => 'B', 'customer_email' => $customer->email,
            'customer_phone' => '1', 'customer_address' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('promotion_redemptions')->insert(['promotion_id' => $promotion->id, 'order_id' => $order, 'restaurant_id' => $this->place->id,
            'user_id' => $customer->id, 'customer_email' => $customer->email, 'discount' => 2, 'eligible_subtotal' => 10,
            'served_at' => now(), 'status' => PromotionRedemption::PAID, 'created_at' => now(), 'updated_at' => now()]);
        $this->menu()->assertJsonPath('promotions', []);
    }

    public function testTheCardsOfTheListsCarryTheDeal()
    {
        $promotion = $this->promotion();
        $type = $this->place->types()->value('types.id');

        $page = $this->getJson("/api/restaurants/{$type}")->assertOk()->json('data');
        $card = collect($page)->firstWhere('id', $this->place->id) ?? null;
        $others = collect($page)->reject(fn ($r) => $r['id'] === $this->place->id);
        $this->assertTrue($others->every(fn ($r) => $r['deal'] === null));
        if ($card !== null) {
            $this->assertSame($promotion->id, $card['deal']['id']);
            $this->assertArrayNotHasKey('opening_hours', $card);
        }
        $this->getJson('/api/restaurantsSearch?q=' . urlencode("Mc Donald"))->assertOk()
            ->assertJsonPath('0.deal.id', $promotion->id)->assertJsonPath('0.deal.now', true);
        $top = collect($this->getJson('/api/restaurantsTopRated')->assertOk()->json());
        $this->assertTrue($top->every(fn ($r) => array_key_exists('deal', $r)));
    }
}
