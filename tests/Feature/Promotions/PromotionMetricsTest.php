<?php

namespace Tests\Feature\Promotions;

use App\Analytics\PromotionMetrics;
use App\Mail\OrderedMessage;
use App\Order;
use App\Promotion;
use App\PromotionRedemption;
use App\Restaurant;
use App\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// The results of a promotion (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §8, step 21): counted orders only, the
// real discount rate, new and returning customers, the days of use; the page, the partner order and the mail show the offers.
class PromotionMetricsTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $rest;

    private User $owner;

    private Promotion $promo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rest = Restaurant::whereNotNull('user_id')->orderBy('id')->firstOrFail();
        $this->owner = User::findOrFail($this->rest->user_id);
        $this->promo = new Promotion(['name' => 'Twenty off', 'kind' => Promotion::PERCENT, 'scope' => Promotion::SCOPE_ITEMS, 'value' => 20]);
        $this->promo->restaurant_id = $this->rest->id;
        $this->promo->status = Promotion::ACTIVE;
        $this->promo->activated_at = now()->subYear();
        $this->promo->save();
    }

    private function order(?User $user, float $price, CarbonImmutable $at, array $extra = []): Order
    {
        return Order::unguarded(fn () => Order::create([
            'restaurant_id' => $this->rest->id, 'user_id' => $user?->id, 'customer_name' => 'A', 'customer_lastName' => 'B',
            'customer_email' => ($user?->email ?? 'guest'.uniqid().'@example.com'), 'customer_phone' => '1', 'customer_address' => 'x',
            'price' => $price, 'status' => Order::PAID, 'created_at' => $at, 'updated_at' => $at, ...$extra,
        ]));
    }

    private function redeem(Order $order, float $discount, float $eligible, array $extra = []): PromotionRedemption
    {
        return PromotionRedemption::unguarded(fn () => PromotionRedemption::create([
            'promotion_id' => $this->promo->id, 'order_id' => $order->id, 'restaurant_id' => $this->rest->id, 'user_id' => $order->user_id,
            'customer_email' => $order->customer_email, 'discount' => $discount, 'eligible_subtotal' => $eligible,
            'served_at' => $order->created_at, 'status' => PromotionRedemption::PAID, ...$extra,
        ]));
    }

    public function testNothingUsedGivesZeroes()
    {
        $m = PromotionMetrics::forPromotion($this->promo);

        $this->assertSame(0, $m['uses']);
        $this->assertNull($m['rate']);
        $this->assertSame(array_fill(0, 7, 0), $m['by_weekday']);
    }

    public function testOnlyPaidAndNotCancelledOrdersCount()
    {
        $at = CarbonImmutable::parse('2030-01-07 12:00:00', 'UTC');
        $a = $this->order(null, 8, $at, ['subtotal' => 10, 'discount' => 2]);
        $b = $this->order(null, 16, $at, ['subtotal' => 20, 'discount' => 4]);
        $cancelled = $this->order(null, 8, $at, ['subtotal' => 10, 'discount' => 2, 'fulfillment_status' => 'cancelled']);
        $pending = $this->order(null, 8, $at, ['subtotal' => 10, 'discount' => 2]);
        $this->redeem($a, 2, 10, ['first_order' => true]);
        $this->redeem($b, 4, 20);
        $this->redeem($cancelled, 2, 10);
        $this->redeem($pending, 2, 10, ['status' => PromotionRedemption::PENDING]);

        $m = PromotionMetrics::forPromotion($this->promo, CarbonImmutable::parse('2030-02-01', 'UTC'));

        $this->assertSame([2, 2, 6.0, 30.0, 24.0, 1], [$m['uses'], $m['customers'], $m['discount'], $m['gross'], $m['paid'], $m['new_customers']]);
        $this->assertSame(0.2, $m['rate']);
        $this->assertSame(2, $m['by_weekday'][0], 'Monday, on the clock of Zurich');
        $this->assertSame(2, $m['by_hour'][13]);
    }

    public function testACustomerWhoCameBackWithin30DaysIsCountedOnlyForOldEnoughOrders()
    {
        $customer = User::where('role', User::CUSTOMER)->firstOrFail();
        $now = CarbonImmutable::parse('2031-06-01', 'UTC');
        $first = $this->order($customer, 8, $now->subDays(90));
        $this->order($customer, 12, $now->subDays(70));
        $this->redeem($first, 2, 10);

        $this->assertSame(1, PromotionMetrics::forPromotion($this->promo, $now)['returning']);

        // an order of 10 days ago has not had its 30 days yet: not counted, whatever the customer did
        $recent = $this->order(User::where('role', User::CUSTOMER)->where('id', '!=', $customer->id)->firstOrFail(), 8, $now->subDays(10));
        $this->redeem($recent, 2, 10);
        $this->assertSame(1, PromotionMetrics::forPromotion($this->promo, $now)['returning']);
    }

    public function testTheAverageOrderWithAndWithoutThePromotion()
    {
        $now = CarbonImmutable::now();
        $with = $this->order(null, 20, $now->subDays(2));
        $this->order(null, 40, $now->subDays(2));
        $this->order(null, 60, $now->subYears(3), ['created_at' => $now->subYears(3)]);
        $this->redeem($with, 4, 24);

        $m = PromotionMetrics::forPromotion($this->promo, $now);

        $this->assertSame(20.0, $m['average_with']);
        $this->assertNotNull($m['average_without']);
    }

    public function testThePageIsForTheOwnerOnly()
    {
        $this->redeem($this->order(null, 8, CarbonImmutable::now()->subDay(), ['subtotal' => 10, 'discount' => 2]), 2, 10);
        $stranger = User::where('role', User::RESTAURATEUR)->where('id', '!=', $this->owner->id)->firstOrFail();

        $this->actingAs($this->owner)->get(route('admin.promotions.results', $this->promo->id))
            ->assertOk()->assertSee('Value of the orders with this promotion')->assertSee('Descriptive')->assertSee('Twenty off');
        $this->actingAs($stranger)->get(route('admin.promotions.results', $this->promo->id))->assertOk()->assertSee('This promotion belongs to another partner');
    }

    public function testTheEmptyPageSaysSo()
    {
        $this->actingAs($this->owner)->get(route('admin.promotions.results', $this->promo->id))->assertOk()->assertSee('Nobody has used this promotion yet.');
    }

    public function testThePartnerOrderAndTheMailShowTheOffers()
    {
        $order = $this->order(null, 8, CarbonImmutable::now(), ['subtotal' => 10, 'discount' => 2]);
        $this->redeem($order, 2, 10);

        $this->actingAs($this->owner)->get(route('admin.orders.show', $order->id))->assertOk()
            ->assertSee('Subtotal')->assertSee('Twenty off')->assertSee('−€2.00');
        $html = (new OrderedMessage(['customer_name' => 'A', 'customer_address' => 'x', 'price' => 8, 'subtotal' => 10, 'discount' => 2]))->render();
        $this->assertStringContainsString('Subtotal', $html);
        $this->assertStringContainsString('−€2.00', $html);
        $plain = (new OrderedMessage(['customer_name' => 'A', 'customer_address' => 'x', 'price' => 8, 'subtotal' => null, 'discount' => 0]))->render();
        $this->assertStringNotContainsString('Subtotal', $plain);
    }

    public function testACampaignWhoseDetailIsGoneIsReadFromTheArchive()
    {
        $this->promo->demo_key = 'camp:test:0';
        $this->promo->save();
        DB::table('promotion_stats')->insert([
            'promotion_key' => 'camp:test:0', 'promotion_id' => $this->promo->id, 'restaurant_id' => $this->rest->id, 'name' => 'Twenty off',
            'type' => 'percent', 'redemptions' => 12, 'customers' => 9, 'new_customers' => 4, 'discount_total' => 30, 'gross_value' => 150,
            'paid_value' => 120, 'status' => 'frozen', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $m = PromotionMetrics::forPromotion($this->promo);
        $this->assertSame([12, 9, 4, 30.0, 0.2, true], [$m['uses'], $m['customers'], $m['new_customers'], $m['discount'], $m['rate'], $m['archived']]);
        $this->actingAs($this->owner)->get(route('admin.promotions.results', $this->promo->id))->assertOk()->assertSee('only its totals are kept');
    }

    public function testTheFormWarnsAboutOtherActivePromotions()
    {
        $this->actingAs($this->owner)->get(route('admin.promotions.create', $this->rest->slug))->assertOk()
            ->assertSee('You have 1 other active promotions here');
    }
}
