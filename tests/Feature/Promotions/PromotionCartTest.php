<?php

namespace Tests\Feature\Promotions;

use App\Plate;
use App\Promotion;
use App\Restaurant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// The bag priced with the promotions (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §5, step 14): GET /api/cart carries
// `pricing`, the departure `at` is validated by the server, POST /api/cart/quote prices a bag that is not in the database.
class PromotionCartTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'guest-token-0123456789-0123456789-012345';

    private Restaurant $rest;

    private $plates;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cart.server' => true]);
        $this->rest = Restaurant::where('name', "Mc Donald's")->firstOrFail();
        $this->plates = Plate::orderable()->where('restaurant_id', $this->rest->id)->orderBy('id')->take(2)->get();
    }

    private function site(): self
    {
        return $this->withCredentials()->withHeader('Referer', config('app.url') . '/')->withCookie('foodsy_cart', self::TOKEN);
    }

    private function fill(): void
    {
        foreach ($this->plates as $plate) {
            $this->site()->putJson("/api/cart/items/{$plate->id}", ['quantity' => 1])->assertOk();
        }
    }

    private function promo(array $attrs): Promotion
    {
        $p = new Promotion($attrs + ['name' => 'Test promo', 'kind' => Promotion::AMOUNT_OFF, 'scope' => Promotion::SCOPE_ORDER, 'value' => 1]);
        $p->restaurant_id = $this->rest->id;
        $p->status = Promotion::ACTIVE;
        $p->save();

        return $p->fresh();
    }

    private function subtotal(): float
    {
        return round($this->plates->sum('price'), 2);
    }

    public function testWithoutPromotionsThePricingIsTheListPrice()
    {
        $this->fill();

        $cart = $this->site()->getJson('/api/cart')->assertOk()->json('cart');
        $this->assertSame($this->subtotal(), (float) $cart['pricing']['total']);
        $this->assertSame(0.0, (float) $cart['pricing']['discount']);
        $this->assertSame([], $cart['pricing']['applied']);
    }

    public function testAnEmptyBagHasNoPricing()
    {
        $this->site()->getJson('/api/cart')->assertOk()->assertJsonPath('cart.pricing', null);
    }

    public function testThePromotionLowersTheTotalOfTheBagAndTheLineKeepsItsListPrice()
    {
        $first = $this->plates[0];
        $promo = $this->promo(['kind' => Promotion::SPECIAL_PRICE, 'scope' => Promotion::SCOPE_ITEMS, 'value' => 1]);
        $promo->targets()->create(['plate_id' => $first->id]);
        $this->fill();

        $cart = $this->site()->getJson('/api/cart')->assertOk()->json('cart');
        $this->assertEqualsWithDelta($this->subtotal() - ($first->price - 1), $cart['pricing']['total'], 0.001);
        $this->assertSame($promo->id, $cart['pricing']['applied'][0]['id']);
        $this->assertEqualsWithDelta($this->subtotal(), $cart['total'], 0.001, 'total stays the list price');
        $line = collect($cart['items'])->firstWhere('plate_id', $first->id);
        $this->assertEqualsWithDelta($first->price - 1, $line['pricing']['discount'], 0.001);
        $this->assertSame($promo->id, $line['pricing']['promotion_id']);
    }

    public function testTheCartPricingIsTheTotalTheOrderCharges()
    {
        $this->promo([]);
        $this->fill();

        $total = $this->site()->getJson('/api/cart')->json('cart.pricing.total');

        $this->assertEqualsWithDelta($this->subtotal() - 1, $total, 0.001);
    }

    public function testABadDepartureIsIgnored()
    {
        $this->promo([]);
        $this->fill();
        $plain = $this->site()->getJson('/api/cart')->json('cart.pricing');

        foreach (['not-a-date', '2001-01-01T10:00:00Z', now()->addDays(40)->toIso8601String()] as $at) {
            $cart = $this->site()->getJson('/api/cart?at=' . urlencode($at))->assertOk()->json('cart');
            $this->assertSame($plain['total'], $cart['pricing']['total'], $at);
        }
    }

    public function testAPromotionThatEndsBeforeTheChosenDepartureDoesNotApply()
    {
        $this->promo(['ends_at' => now()->addMinutes(30)]);
        $this->fill();
        // the departure is a valid future time of this restaurant, found with the same endpoint the site uses
        $slots = collect($this->getJson("/api/restaurants/{$this->rest->slug}/departures")->assertOk()->json('days'))
            ->flatMap(fn ($d) => $d['slots'])->pluck('at');
        $late = $slots->first(fn ($at) => strtotime($at) > now()->addHour()->timestamp);
        $this->assertNotNull($late);

        $cart = $this->site()->getJson('/api/cart?at=' . urlencode($late))->assertOk()->json('cart');

        $this->assertSame([], $cart['pricing']['applied']);
        $this->assertEqualsWithDelta($this->subtotal(), $cart['pricing']['total'], 0.001);
    }

    public function testTheQuoteOfABagOutsideTheDatabase()
    {
        config(['cart.server' => false]);
        $this->promo([]);

        $lines = $this->plates->map(fn ($p) => ['plate_id' => $p->id, 'quantity' => 1])->all();
        $quote = $this->postJson('/api/cart/quote', ['restaurant_id' => $this->rest->id, 'lines' => $lines])
            ->assertOk()->assertJsonPath('pricing.discount', 1);
        $this->assertEqualsWithDelta($this->subtotal() - 1, $quote->json('pricing.total'), 0.001);
        $this->assertDatabaseCount('carts', 0);

        $this->postJson('/api/cart/quote', ['restaurant_id' => $this->rest->id, 'lines' => []])->assertStatus(422);
    }
}
