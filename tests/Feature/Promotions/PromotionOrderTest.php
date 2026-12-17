<?php

namespace Tests\Feature\Promotions;

use App\Order;
use App\Payments\FakeGateway;
use App\Plate;
use App\Promotion;
use App\PromotionRedemption;
use App\Restaurant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

// POST /api/orders with promotions (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §2.4): the discount is computed by the server
// at the departure time, the total the customer saw is checked, the redemptions are pending with the order and paid
// after the charge, and a declined payment gives them back.
class PromotionOrderTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $rest;

    /** @var array<int, Plate> */
    private $plates;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->rest = Restaurant::where('name', "Mc Donald's")->firstOrFail();
        $this->plates = Plate::where('restaurant_id', $this->rest->id)->orderBy('id')->take(2)->get();
        // the plates of this restaurant are priced above 1 euro: the tests count on it
        $this->assertGreaterThan(1.0, $this->plates->min('price'));
    }

    private function subtotal(): float
    {
        return round($this->plates->sum('price'), 2);
    }

    private function payload(array $overrides = []): array
    {
        return [
            'restaurant_id' => $this->rest->id, 'customer_name' => 'Mario', 'customer_lastName' => 'Rossi',
            'customer_email' => 'mario.rossi@example.com', 'customer_phone' => '0791234567', 'customer_address' => 'Langstrasse 1',
            'plates' => $this->plates->pluck('id')->all(), 'payment_nonce' => FakeGateway::VALID_NONCE, ...$overrides,
        ];
    }

    private function promo(array $attrs, ?Restaurant $at = null): Promotion
    {
        $p = new Promotion($attrs + ['name' => 'Test promo', 'kind' => Promotion::AMOUNT_OFF, 'scope' => Promotion::SCOPE_ORDER, 'value' => 1]);
        $p->restaurant_id = ($at ?? $this->rest)->id;
        $p->status = Promotion::ACTIVE;
        $p->save();

        return $p->fresh();
    }

    public function testWithoutPromotionsTheOrderIsUnchanged()
    {
        $this->postJson('/api/orders', $this->payload())->assertOk()->assertJsonPath('status', Order::PAID);

        $order = Order::latest('id')->first();
        $this->assertSame($this->subtotal(), $order->price);
        $this->assertSame($this->subtotal(), $order->subtotal);
        $this->assertSame(0.0, $order->discount);
        $this->assertSame(0, $order->redemptions()->count());
    }

    public function testAnOrderPromotionLowersTheChargedAmountAndIsConfirmedAtPayment()
    {
        $promo = $this->promo([]);

        $this->postJson('/api/orders', $this->payload(['expected_total' => $this->subtotal() - 1]))
            ->assertOk()->assertJsonPath('status', Order::PAID)->assertJsonPath('discount', 1);

        $order = Order::latest('id')->first();
        $this->assertSame(round($this->subtotal() - 1, 2), $order->price, 'price = what is charged');
        $this->assertSame($this->subtotal(), $order->subtotal);
        $this->assertSame(1.0, $order->discount);
        $redemption = $order->redemptions()->firstOrFail();
        $this->assertSame($promo->id, $redemption->promotion_id);
        $this->assertSame(PromotionRedemption::PAID, $redemption->status);
        $this->assertSame(1.0, $redemption->discount);
        $this->assertSame($this->subtotal(), $redemption->eligible_subtotal);
        $this->assertTrue($redemption->first_order);
        $promo = $promo->fresh();
        $this->assertSame(1, $promo->redemptions_count);
        $this->assertSame(1.0, $promo->discount_total);
    }

    public function testASpecialPriceIsSavedOnTheLineAndTheListPriceStaysThePricePaid()
    {
        $first = $this->plates[0];
        $special = $this->promo(['kind' => Promotion::SPECIAL_PRICE, 'scope' => Promotion::SCOPE_ITEMS, 'value' => 1]);
        $special->targets()->create(['plate_id' => $first->id]);

        $this->postJson('/api/orders', $this->payload())->assertOk()->assertJsonPath('status', Order::PAID);

        $line = DB::table('order_plate')->where('order_id', Order::latest('id')->value('id'))->where('plate_id', $first->id)->first();
        $this->assertSame(round($first->price, 2), round((float) $line->unit_price, 2), 'the list price is kept');
        $this->assertSame(round($first->price - 1, 2), round((float) $line->discount, 2));
        $this->assertSame($special->id, (int) $line->promotion_id);
        $this->assertSame(round($this->subtotal() - ($first->price - 1), 2), Order::latest('id')->first()->price);
    }

    public function testAWrongExpectedTotalChargesNothingAndSendsTheNewQuote()
    {
        $this->promo([]);
        $before = Order::count();

        $response = $this->postJson('/api/orders', $this->payload(['expected_total' => $this->subtotal()]))
            ->assertOk()->assertJsonStructure(['errors' => ['total'], 'quote' => ['total', 'discount', 'applied', 'lines']]);
        $this->assertEqualsWithDelta($this->subtotal() - 1, $response->json('quote.total'), 0.001);

        $this->assertSame($before, Order::count(), 'no order was created');
        $this->assertSame(0, PromotionRedemption::count());
    }

    public function testADeclinedPaymentGivesThePromotionBack()
    {
        $promo = $this->promo([]);

        $this->postJson('/api/orders', $this->payload(['payment_nonce' => FakeGateway::DECLINED_NONCE]))->assertOk()->assertJsonStructure(['errors' => ['payment']]);

        $this->assertSame(0, PromotionRedemption::count());
        $this->assertSame(0, $promo->fresh()->redemptions_count);
        $this->assertSame(Order::FAILED, Order::latest('id')->first()->status);
    }

    public function testTheLimitOfRedemptionsStopsTheDiscountForTheNextOrder()
    {
        $this->promo(['max_redemptions' => 1]);

        $this->postJson('/api/orders', $this->payload())->assertOk()->assertJsonPath('discount', 1);
        $this->postJson('/api/orders', $this->payload())->assertOk()->assertJsonPath('discount', 0);
        // the second customer had seen the discounted total: nothing is charged and the new total is explained
        $this->postJson('/api/orders', $this->payload(['expected_total' => round($this->subtotal() - 1, 2)]))
            ->assertOk()->assertJsonStructure(['errors' => ['total']]);
    }

    public function testThePerCustomerLimitCountsTheEmailOfAGuest()
    {
        $this->promo(['max_per_customer' => 1]);

        $this->postJson('/api/orders', $this->payload())->assertOk()->assertJsonPath('discount', 1);
        $this->postJson('/api/orders', $this->payload())->assertOk()->assertJsonPath('discount', 0);
        $this->postJson('/api/orders', $this->payload(['customer_email' => 'someone.else@example.com']))->assertOk()->assertJsonPath('discount', 1);
    }

    public function testPausedPromotionsOtherRestaurantsAndSegmentsDoNotApplyToAGuest()
    {
        $paused = $this->promo([]);
        $paused->forceFill(['status' => Promotion::PAUSED])->save();
        $this->promo([], Restaurant::where('id', '!=', $this->rest->id)->firstOrFail());
        $this->promo(['audience' => 'regular']);

        $this->postJson('/api/orders', $this->payload())->assertOk()->assertJsonPath('discount', 0);
    }

    public function testThePromotionIsEvaluatedOnTheDepartureTimeOfAScheduledOrder()
    {
        // a promotion that starts tomorrow does not apply now, but does to an order scheduled for after it starts
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-16 12:00:00', 'Europe/Zurich'));
        $this->rest->openingHours()->delete();
        $startsLater = $this->promo(['starts_at' => '2026-12-17 08:00:00']);

        $this->postJson('/api/orders', $this->payload())->assertOk()->assertJsonPath('discount', 0);
        $this->postJson('/api/orders', $this->payload(['scheduled_for' => '2026-12-17T10:00:00Z']))->assertOk()->assertJsonPath('discount', 1);

        $this->assertSame('2026-12-17 10:00:00', $startsLater->redemptions()->firstOrFail()->served_at->utc()->toDateTimeString());
    }

    public function testMyOrdersShowsWhatTheOffersTookOff()
    {
        $order = Order::whereNotNull('user_id')->orderBy('id')->firstOrFail();
        $order->forceFill(['subtotal' => $order->price + 3, 'discount' => 3])->save();
        $line = DB::table('order_plate')->where('order_id', $order->id)->orderBy('id')->first();
        DB::table('order_plate')->where('id', $line->id)->update(['discount' => 3]);

        $found = collect($this->actingAs($order->user)->getJson('/api/me/orders?page=1')->assertOk()->json('data'));
        // the newest page may not hold it: read the order through the same payload
        $payload = \App\Http\Controllers\Api\MyOrdersController::payload($order->fresh(['restaurant', 'plates']));

        $this->assertSame(3.0, $payload['discount']);
        $this->assertEqualsWithDelta($order->price + 3, $payload['subtotal'], 0.001);
        $this->assertContains(3.0, array_column($payload['lines'], 'discount'));
        $this->assertTrue($found->every(fn ($o) => array_key_exists('discount', $o) && array_key_exists('subtotal', $o)));
    }
}
