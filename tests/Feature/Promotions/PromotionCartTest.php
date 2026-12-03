<?php

namespace Tests\Feature\Promotions;

use App\Payments\FakeGateway;
use App\Plate;
use App\Promotion;
use App\Restaurant;
use App\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

// The bag priced with the promotions (§2.2, §7.2): "pricing" in every answer of /api/cart*, at the departure "at"
// (checked by the server, ignored when refused), the same quote for a browser bag (POST /api/cart/quote) and the same
// total charged by POST /api/orders; "promoEnded" once when a promotion in the bag ends. Mc Donald's is open
// 11:00–14:00 and 18:00–23:00 every day (Zurich); "now" = Monday 2026-12-07 12:00.
class PromotionCartTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'promo-cart-token-0123456789-0123456789-0';

    private Restaurant $place;

    private Plate $plate;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cart.server' => true]);
        Mail::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-07 12:00', 'Europe/Zurich'));
        $this->place = Restaurant::where('name', "Mc Donald's")->firstOrFail();
        DB::table('opening_hours')->where('restaurant_id', $this->place->id)->delete();
        foreach (range(0, 6) as $weekday) {
            DB::table('opening_hours')->insert([
                ['restaurant_id' => $this->place->id, 'weekday' => $weekday, 'opens_at' => '11:00:00', 'closes_at' => '14:00:00'],
                ['restaurant_id' => $this->place->id, 'weekday' => $weekday, 'opens_at' => '18:00:00', 'closes_at' => '23:00:00'],
            ]);
        }
        $this->plate = Plate::orderable()->where('restaurant_id', $this->place->id)->orderBy('id')->firstOrFail();
        $this->plate->price = 10;
        $this->plate->save();
    }

    private function site(): self
    {
        return $this->withCredentials()->withHeader('Referer', config('app.url') . '/')->withCookie('foodsy_cart', self::TOKEN);
    }

    private function promotion(array $rules = []): Promotion
    {
        $promotion = new Promotion(['name' => 'Happy hour', 'kind' => Promotion::PERCENT, 'scope' => Promotion::ITEMS, 'value' => 20,
            'audience' => Promotion::ALL, 'weekdays' => Promotion::EVERY_DAY, ...$rules]);
        $promotion->restaurant_id = $this->place->id;
        $promotion->status = Promotion::ACTIVE;
        $promotion->save();

        return $promotion;
    }

    private function zurich(string $time): string
    {
        return CarbonImmutable::parse($time, 'Europe/Zurich')->utc()->toIso8601ZuluString();
    }

    private function bag(int $quantity = 2, ?string $at = null): TestResponse
    {
        return $this->site()->putJson("/api/cart/items/{$this->plate->id}", ['quantity' => $quantity, 'at' => $at])->assertOk();
    }

    public function testTheBagCarriesThePriceWithThePromotions()
    {
        // no promotion: pricing = the list price
        $this->bag()->assertJsonPath('cart.total', 20)->assertJsonPath('cart.pricing.total', 20)->assertJsonPath('cart.pricing.discount', 0);

        $promotion = $this->promotion();
        $line = $this->plate->id . ':';
        $this->site()->getJson('/api/cart')
            ->assertJsonPath('cart.total', 20)
            ->assertJsonPath('cart.pricing.subtotal', 20)
            ->assertJsonPath('cart.pricing.discount', 4)
            ->assertJsonPath('cart.pricing.total', 16)
            ->assertJsonPath('cart.pricing.lines.0.line', $line)
            ->assertJsonPath('cart.pricing.lines.0.unit_discount', 2)
            ->assertJsonPath('cart.pricing.applied.0.id', $promotion->id)
            ->assertJsonPath('cart.pricing.served_at', $this->zurich('2026-12-07 12:00'));
    }

    public function testTheDepartureAtDecidesTheCalendar()
    {
        $this->promotion(['time_from' => '18:00', 'time_to' => '20:00']);

        // now (lunch): outside the happy hour
        $this->bag()->assertJsonPath('cart.pricing.total', 20);
        // scheduled at 18:30: inside, on every route of the bag (body or query)
        $this->bag(2, $this->zurich('2026-12-07 18:30'))->assertJsonPath('cart.pricing.total', 16);
        $this->site()->getJson('/api/cart?at=' . urlencode($this->zurich('2026-12-07 18:30')))->assertJsonPath('cart.pricing.total', 16);
        // refused (closed at 16:00, beyond 7 days, not a date): the default departure, never an error
        $this->site()->getJson('/api/cart?at=' . urlencode($this->zurich('2026-12-07 16:00')))->assertOk()->assertJsonPath('cart.pricing.total', 20);
        $this->site()->getJson('/api/cart?at=' . urlencode($this->zurich('2026-12-20 18:30')))->assertOk()->assertJsonPath('cart.pricing.total', 20);
        $this->site()->getJson('/api/cart?at=tomorrow-ish')->assertOk()->assertJsonPath('cart.pricing.served_at', $this->zurich('2026-12-07 12:00'));
    }

    public function testBagQuoteAndOrderAgree()
    {
        $this->promotion(['kind' => Promotion::AMOUNT_OFF, 'scope' => Promotion::ORDER, 'value' => 3, 'min_subtotal' => 15]);
        $this->promotion(['value' => 10, 'stackable' => true]);
        $at = $this->zurich('2026-12-07 19:00');

        $bag = $this->bag(3, $at)->json('cart.pricing');
        $quote = $this->postJson('/api/cart/quote', ['lines' => [['plate_id' => $this->plate->id, 'quantity' => 3]], 'at' => $at])->assertOk()->json('pricing');
        $this->assertSame($bag, $quote);

        $order = $this->postJson('/api/orders', [
            'restaurant_id' => $this->place->id, 'customer_name' => 'Ada', 'customer_lastName' => 'Byron',
            'customer_email' => 'ada@example.com', 'customer_phone' => '0441234567', 'customer_address' => 'Seestrasse 1',
            'lines' => [['plate_id' => $this->plate->id, 'quantity' => 3]], 'payment_nonce' => FakeGateway::VALID_NONCE,
            'scheduled_for' => $at, 'expected_total' => $bag['total'],
        ])->assertOk();
        $order->assertJsonPath('price', $bag['total'])->assertJsonPath('discount', $bag['discount']);
    }

    public function testTheQuoteOfABrowserBag()
    {
        config(['cart.server' => false]);
        $this->promotion();

        $this->postJson('/api/cart/quote', ['lines' => [['plate_id' => $this->plate->id, 'quantity' => 1]]])
            ->assertOk()->assertJsonPath('pricing.total', 8)->assertJsonPath('pricing.served_at', $this->zurich('2026-12-07 12:00'));
        $other = Plate::orderable()->where('restaurant_id', '<>', $this->place->id)->firstOrFail();
        $this->postJson('/api/cart/quote', ['lines' => [['plate_id' => $this->plate->id, 'quantity' => 1], ['plate_id' => $other->id, 'quantity' => 1]]])
            ->assertStatus(422)->assertJsonPath('code', 'not_on_menu');
        $this->postJson('/api/cart/quote', ['lines' => []])->assertStatus(422);
    }

    public function testSegmentsComeFromTheSession()
    {
        $this->promotion(['audience' => 'new']);

        // a guest: the promotion is for the logged-in new customers, with a hint to log in
        $this->bag()->assertJsonPath('cart.pricing.total', 20)->assertJsonPath('cart.pricing.hints.0.code', 'login');
        // a new customer account
        $this->actingAs(User::factory()->create());
        $this->bag()->assertJsonPath('cart.pricing.total', 16);
    }

    public function testAPromotionThatEndsInTheBagIsToldOnce()
    {
        $promotion = $this->promotion();
        $threshold = $this->promotion(['kind' => Promotion::AMOUNT_OFF, 'scope' => Promotion::ORDER, 'value' => 1, 'min_subtotal' => 15, 'stackable' => true]);
        $promotion->forceFill(['stackable' => true])->save();
        $this->bag()->assertJsonPath('cart.pricing.total', 15)->assertJsonPath('notices', []);

        // below the minimum: a hint, not "ended"
        $this->bag(1)->assertJsonPath('notices', [])->assertJsonPath('cart.pricing.hints.0.code', 'min_subtotal');
        $this->bag(2)->assertJsonPath('cart.pricing.total', 15);

        // paused by the restaurant while in the bag: told once
        $promotion->forceFill(['status' => Promotion::PAUSED])->save();
        $this->site()->getJson('/api/cart')
            ->assertJsonPath('cart.pricing.total', 19)
            ->assertJsonPath('notices', [['code' => 'promoEnded', 'params' => ['promotion' => 'Happy hour']]]);
        $this->site()->getJson('/api/cart')->assertJsonPath('notices', []);
        $this->assertSame([$threshold->id], \App\Cart::firstWhere('guest_token', \App\Carts\CartService::hashToken(self::TOKEN))->promotions);
    }
}
