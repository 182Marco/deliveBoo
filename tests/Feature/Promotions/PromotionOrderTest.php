<?php

namespace Tests\Feature\Promotions;

use App\Order;
use App\Payments\FakeGateway;
use App\Plate;
use App\Promotion;
use App\PromotionRedemption;
use App\Restaurant;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

// The moment of truth (§2.4): POST /api/orders prices the bag with the promotion engine, charges the discounted total,
// writes the discounts on the order and its lines, reserves the redemptions with the order (pending), confirms them
// after the charge (paid, counters, first_order) and deletes them when the payment is declined. expected_total stops
// a payment whose total changed. Limits, budgets and uses per customer (account or guest email) are checked there.
class PromotionOrderTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $place;

    private Plate $plate;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->place = Restaurant::where('name', "Mc Donald's")->firstOrFail();
        $this->plate = Plate::where('restaurant_id', $this->place->id)->orderBy('id')->get()->first(fn (Plate $p) => $p->isOrderable());
        // a round price makes the expected amounts readable
        $this->plate->price = 10;
        $this->plate->save();
    }

    private function promotion(array $rules = [], string $status = Promotion::ACTIVE): Promotion
    {
        $promotion = new Promotion(['name' => 'Ten off', 'kind' => Promotion::PERCENT, 'scope' => Promotion::ITEMS, 'value' => 10,
            'audience' => Promotion::ALL, 'weekdays' => Promotion::EVERY_DAY, ...$rules]);
        $promotion->restaurant_id = $this->place->id;
        $promotion->status = $status;
        $promotion->save();

        return $promotion;
    }

    private function order(array $overrides = [], int $quantity = 2): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/orders', [
            'restaurant_id' => $this->place->id, 'customer_name' => 'Ada', 'customer_lastName' => 'Byron',
            'customer_email' => 'ada@example.com', 'customer_phone' => '0441234567', 'customer_address' => 'Seestrasse 1',
            'lines' => [['plate_id' => $this->plate->id, 'quantity' => $quantity]], 'payment_nonce' => FakeGateway::VALID_NONCE,
            ...$overrides,
        ])->assertOk();
    }

    public function testTheDiscountedTotalIsChargedAndRecorded()
    {
        $promotion = $this->promotion();

        $response = $this->order();
        $response->assertJsonPath('status', Order::PAID)->assertJsonPath('price', 18)->assertJsonPath('subtotal', 20)->assertJsonPath('discount', 2);

        $order = Order::findOrFail($response->json('id'));
        $this->assertSame([18.0, 20.0, 2.0], [$order->price, $order->subtotal, $order->discount]);
        $line = DB::table('order_plate')->where('order_id', $order->id)->first();
        $this->assertEquals(10, $line->unit_price);
        $this->assertEquals(2, $line->discount);
        $this->assertSame($promotion->id, (int) $line->promotion_id);

        $redemption = PromotionRedemption::where('order_id', $order->id)->sole();
        $this->assertSame(PromotionRedemption::PAID, $redemption->status);
        $this->assertSame([2.0, 20.0, true], [$redemption->discount, $redemption->eligible_subtotal, $redemption->first_order]);
        $this->assertSame('ada@example.com', $redemption->customer_email);
        $this->assertSame([1, 2.0], [$promotion->fresh()->redemptions_count, $promotion->fresh()->discount_total]);

        // the same guest again: not a first order any more
        $second = $this->order(['customer_email' => 'ADA@example.com']);
        $this->assertFalse(PromotionRedemption::where('order_id', $second->json('id'))->sole()->first_order);
    }

    public function testAnOrderPromotionAndAnOrderWithoutPromotions()
    {
        $this->order()->assertJsonPath('price', 20)->assertJsonPath('discount', 0);
        $this->assertSame(0, PromotionRedemption::count());

        $promotion = $this->promotion(['kind' => Promotion::AMOUNT_OFF, 'scope' => Promotion::ORDER, 'value' => 5, 'min_subtotal' => 15]);
        $this->order([], 1)->assertJsonPath('price', 10);
        $id = $this->order()->assertJsonPath('price', 15)->json('id');
        $this->assertNull(DB::table('order_plate')->where('order_id', $id)->value('promotion_id'));
        $this->assertEquals(5, PromotionRedemption::where('promotion_id', $promotion->id)->sole()->discount);
    }

    public function testADifferentExpectedTotalStopsThePayment()
    {
        $this->promotion();
        $orders = Order::count();

        $this->order(['expected_total' => 20])
            ->assertJsonPath('errors.total.0', __('api.order.totalChanged'))
            ->assertJsonPath('quote.total', 18)
            ->assertJsonPath('quote.discount', 2);
        $this->assertSame($orders, Order::count());
        $this->assertSame(0, PromotionRedemption::count());

        $this->order(['expected_total' => 18])->assertJsonPath('status', Order::PAID)->assertJsonPath('price', 18);
    }

    public function testADeclinedPaymentReleasesTheRedemption()
    {
        $promotion = $this->promotion(['max_redemptions' => 1]);

        $this->order(['payment_nonce' => FakeGateway::DECLINED_NONCE])->assertJsonStructure(['errors' => ['payment']]);
        $this->assertSame(Order::FAILED, Order::latest('id')->first()->status);
        $this->assertSame(0, PromotionRedemption::count());
        $this->assertSame(0, $promotion->fresh()->redemptions_count);

        // the use is still there for the next payment
        $this->order()->assertJsonPath('price', 18);
    }

    public function testLimitsBudgetsAndUsesPerCustomer()
    {
        $once = $this->promotion(['max_per_customer' => 1]);
        $this->order()->assertJsonPath('price', 18);
        // the same guest email: used; another email: still valid
        $this->order(['customer_email' => 'Ada@Example.com'])->assertJsonPath('price', 20);
        $this->order(['customer_email' => 'grace@example.com'])->assertJsonPath('price', 18);
        $once->forceFill(['status' => Promotion::PAUSED])->save();

        // the last use is taken by the first payment only
        $last = $this->promotion(['max_redemptions' => 1]);
        $this->order()->assertJsonPath('price', 18);
        $this->order()->assertJsonPath('price', 20);
        $last->forceFill(['status' => Promotion::PAUSED])->save();

        // a budget is never spent by half
        $this->promotion(['budget' => 3]);
        $this->order()->assertJsonPath('price', 18);
        $this->order()->assertJsonPath('price', 20);
        $this->order([], 1)->assertJsonPath('price', 9);
    }

    public function testAPendingPaymentHoldsTheLastUseForAWhile()
    {
        $promotion = $this->promotion(['max_redemptions' => 1]);
        $pending = DB::table('orders')->insertGetId(['restaurant_id' => $this->place->id, 'price' => 18, 'status' => Order::PENDING,
            'customer_name' => 'P', 'customer_lastName' => 'P', 'customer_email' => 'p@example.com', 'customer_phone' => '1',
            'customer_address' => 'x', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('promotion_redemptions')->insert(['promotion_id' => $promotion->id, 'order_id' => $pending,
            'restaurant_id' => $this->place->id, 'customer_email' => 'p@example.com', 'discount' => 2, 'eligible_subtotal' => 20,
            'served_at' => now(), 'status' => PromotionRedemption::PENDING, 'created_at' => now(), 'updated_at' => now()]);

        $this->order()->assertJsonPath('price', 20);
        // an interrupted payment no longer holds it after promotions.pending_hold_minutes
        $this->travel(config('promotions.pending_hold_minutes') + 1)->minutes();
        $this->order()->assertJsonPath('price', 18);
    }

    public function testSegmentsComeFromTheSessionAndPausedPromotionsNeverApply()
    {
        $this->promotion(['value' => 50], Promotion::PAUSED);
        $this->promotion(['audience' => 'new']);

        // a guest: only the promotions for everybody
        $this->order()->assertJsonPath('price', 20);
        // a customer account that never ordered here: new
        $customer = User::factory()->create();
        $this->actingAs($customer)->postJson('/api/orders', [
            'restaurant_id' => $this->place->id, 'customer_name' => 'Ada', 'customer_lastName' => 'Byron',
            'customer_email' => $customer->email, 'customer_phone' => '0441234567', 'customer_address' => 'Seestrasse 1',
            'lines' => [['plate_id' => $this->plate->id, 'quantity' => 2]], 'payment_nonce' => FakeGateway::VALID_NONCE,
        ])->assertOk()->assertJsonPath('price', 18);
        $this->assertSame($customer->id, PromotionRedemption::latest('id')->first()->user_id);
        // a restaurateur orders as a guest
        $this->actingAs(User::where('role', User::RESTAURATEUR)->firstOrFail());
        $this->order(['customer_email' => 'owner@example.com'])->assertJsonPath('price', 20);
    }
}
