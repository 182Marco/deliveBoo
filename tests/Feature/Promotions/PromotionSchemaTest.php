<?php

namespace Tests\Feature\Promotions;

use App\Order;
use App\Plate;
use App\Promotion;
use App\PromotionRedemption;
use App\Restaurant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// Tables, casts and relations of the promotions (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §3). Each test runs in a
// transaction on the seeded database (tests/TestCase.php).
class PromotionSchemaTest extends TestCase
{
    use RefreshDatabase;

    private function promotion(array $extra = []): Promotion
    {
        $restaurant = Restaurant::query()->firstOrFail();
        $promotion = new Promotion(['name' => 'Lunch -20%', 'kind' => Promotion::PERCENT, 'value' => 20] + $extra);
        $promotion->restaurant_id = $restaurant->id;
        $promotion->save();

        return $promotion->fresh();
    }

    public function testADefaultPromotionIsADraftForEveryoneEveryDayAndFollowsTheRestaurant()
    {
        $promotion = $this->promotion();

        $this->assertSame(Promotion::DRAFT, $promotion->status);
        $this->assertSame(Promotion::SCOPE_ITEMS, $promotion->scope);
        $this->assertSame(Promotion::ALL, $promotion->audience);
        $this->assertSame(Promotion::EVERY_DAY, $promotion->weekdays);
        $this->assertFalse($promotion->stackable);
        $this->assertSame(0, $promotion->redemptions_count);
        $this->assertSame(0.0, $promotion->discount_total);
        $this->assertNull($promotion->demo_key);
        $this->assertSame(20.0, $promotion->value, 'DECIMAL comes back as a number');
        $this->assertTrue($promotion->restaurant->promotions->contains($promotion));
    }

    public function testTheStateTheCountersAndTheDemoKeyCannotBeSetFromARequest()
    {
        $promotion = $this->promotion([
            'status' => Promotion::ACTIVE, 'redemptions_count' => 99, 'discount_total' => 500,
            'activated_at' => now(), 'demo_key' => 'x', 'restaurant_id' => 0,
        ]);

        $this->assertSame(Promotion::DRAFT, $promotion->status);
        $this->assertSame(0, $promotion->redemptions_count);
        $this->assertSame(0.0, $promotion->discount_total);
        $this->assertNull($promotion->activated_at);
        $this->assertNull($promotion->demo_key);
        $this->assertGreaterThan(0, $promotion->restaurant_id);
    }

    public function testTheSegmentParametersAndTheDatesAreCast()
    {
        $promotion = $this->promotion(['audience' => 'regular', 'audience_params' => ['orders' => 6], 'ends_at' => '2027-01-31 22:59:00']);

        $this->assertSame(['orders' => 6], $promotion->audience_params);
        $this->assertSame('2027-01-31 22:59:00', $promotion->ends_at->utc()->toDateTimeString());
    }

    public function testADishOrACourseIsATargetOnlyOncePerPromotion()
    {
        $promotion = $this->promotion();
        $plate = Plate::query()->where('restaurant_id', $promotion->restaurant_id)->firstOrFail();

        $promotion->targets()->create(['course' => 'pizza']);
        $promotion->targets()->create(['plate_id' => $plate->id, 'excluded' => true]);
        $this->assertCount(2, $promotion->targets);
        $this->assertTrue($promotion->targets->firstWhere('plate_id', $plate->id)->excluded);

        $this->expectException(QueryException::class);
        // the same dish cannot be both included and excluded
        $promotion->targets()->create(['plate_id' => $plate->id, 'excluded' => false]);
    }

    public function testARedemptionFreezesThePromotionAndIsUniquePerOrder()
    {
        $promotion = $this->promotion();
        $order = Order::query()->where('restaurant_id', $promotion->restaurant_id)->firstOrFail();
        $this->assertFalse($promotion->isFrozen());

        $redemption = new PromotionRedemption([
            'promotion_id' => $promotion->id, 'order_id' => $order->id, 'restaurant_id' => $promotion->restaurant_id,
            'customer_email' => 'a@example.test', 'discount' => 2.5, 'eligible_subtotal' => 12.5, 'first_order' => true,
            'served_at' => now(),
        ]);
        $redemption->save();
        $redemption = $redemption->fresh();

        $this->assertSame(PromotionRedemption::PENDING, $redemption->status);
        $this->assertSame(2.5, $redemption->discount);
        $this->assertTrue($redemption->first_order);
        $this->assertTrue($promotion->fresh()->isFrozen());
        $this->assertTrue($order->redemptions->contains($redemption));
        $this->assertSame(0, PromotionRedemption::query()->paid()->count());

        $this->expectException(QueryException::class);
        PromotionRedemption::query()->create([
            'promotion_id' => $promotion->id, 'order_id' => $order->id, 'restaurant_id' => $promotion->restaurant_id,
            'discount' => 1, 'eligible_subtotal' => 5, 'served_at' => now(),
        ]);
    }

    public function testThePastOrdersHaveNoDiscountAndNoSubtotal()
    {
        $order = Order::query()->firstOrFail();

        $this->assertNull($order->subtotal, 'null = an order made before the promotions');
        $this->assertSame(0.0, $order->discount);
        $this->assertSame(0, DB::table('order_plate')->where('discount', '>', 0)->count());
        $this->assertSame(0, DB::table('order_plate')->whereNotNull('promotion_id')->count());
    }
}
