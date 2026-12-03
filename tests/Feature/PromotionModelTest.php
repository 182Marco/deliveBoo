<?php

namespace Tests\Feature;

use App\Order;
use App\Plate;
use App\Promotion;
use App\PromotionRedemption;
use App\Restaurant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// Schema and models of the promotions (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §3, step 10): what the
// client may never set, casts, relations, delete rules, discount columns of orders and order lines.
class PromotionModelTest extends TestCase
{
    use RefreshDatabase;

    private function restaurant(): Restaurant
    {
        return Restaurant::whereHas('plates')->orderBy('id')->firstOrFail();
    }

    private function promotion(Restaurant $restaurant, array $values = []): Promotion
    {
        $promotion = $restaurant->promotions()->make($values + ['name' => 'Lunch', 'kind' => Promotion::PERCENT, 'scope' => Promotion::ITEMS, 'value' => 15]);
        $promotion->status = Promotion::ACTIVE;
        $promotion->save();

        return $promotion->refresh();
    }

    private function order(Restaurant $restaurant): Order
    {
        $order = new Order(['price' => 20, 'customer_name' => 'Pia', 'customer_lastName' => 'Person', 'customer_email' => 'pia@example.org',
            'customer_phone' => '044', 'customer_address' => 'Seestrasse 1', 'restaurant_id' => $restaurant->id]);
        $order->status = Order::PAID;
        $order->save();

        return $order;
    }

    public function testDefaultsCastsAndWhatIsNotFillable()
    {
        $restaurant = $this->restaurant();
        $promotion = new Promotion([
            'name' => 'x', 'kind' => Promotion::AMOUNT_OFF, 'scope' => Promotion::ORDER, 'value' => '5.50',
            'audience' => 'regular', 'audience_params' => ['min_orders' => 5], 'starts_at' => '2026-12-05 10:00:00',
            // never from a form: the partner actions, the order flow and the demo system write these
            'status' => Promotion::ACTIVE, 'redemptions_count' => 99, 'discount_total' => 999, 'activated_at' => now(), 'demo_key' => 'x',
        ]);
        $promotion->restaurant_id = $restaurant->id;
        $promotion->save();
        $promotion->refresh();

        $this->assertSame(Promotion::DRAFT, $promotion->status);
        $this->assertSame(0, $promotion->redemptions_count);
        $this->assertSame(0.0, $promotion->discount_total);
        $this->assertNull($promotion->activated_at);
        $this->assertNull($promotion->demo_key);
        $this->assertSame(5.5, $promotion->value);
        $this->assertSame(['min_orders' => 5], $promotion->audience_params);
        $this->assertSame(Promotion::EVERY_DAY, $promotion->weekdays);
        $this->assertFalse($promotion->stackable);
        $this->assertSame('2026-12-05 10:00:00', $promotion->starts_at->toDateTimeString());
        $this->assertSame([], (new PromotionRedemption)->getFillable(), 'redemptions are written only by the order flow');
        $this->assertNotContains('subtotal', (new Order)->getFillable());
        $this->assertNotContains('discount', (new Order)->getFillable());
    }

    public function testRelationsTargetsAndRedemptions()
    {
        $restaurant = $this->restaurant();
        $plate = $restaurant->plates()->firstOrFail();
        $promotion = $this->promotion($restaurant);
        $promotion->targets()->createMany([['plate_id' => $plate->id], ['course' => Plate::COURSES[0], 'excluded' => true]]);
        $order = $this->order($restaurant);
        $order->plates()->attach($plate->id, ['quantity' => 2, 'unit_price' => 10, 'options_key' => '', 'discount' => 3, 'promotion_id' => $promotion->id]);
        $redemption = new PromotionRedemption;
        $redemption->forceFill(['promotion_id' => $promotion->id, 'order_id' => $order->id, 'restaurant_id' => $restaurant->id,
            'customer_email' => 'pia@example.org', 'discount' => 3, 'eligible_subtotal' => 20, 'served_at' => now(), 'status' => PromotionRedemption::PAID])->save();

        $this->assertTrue($restaurant->promotions()->whereKey($promotion->id)->exists());
        $this->assertSame([$plate->id, null], $promotion->targets()->orderBy('id')->pluck('plate_id')->all());
        $this->assertTrue($promotion->targets()->where('excluded', true)->value('excluded'));
        $this->assertTrue($promotion->isLocked());
        $this->assertSame($promotion->id, $order->redemptions()->value('promotion_id'));
        $line = $order->plates()->firstOrFail()->pivot;
        $this->assertEquals(3, $line->discount);
        $this->assertSame($promotion->id, (int) $line->promotion_id);
        // a soft-deleted promotion stays reachable from its redemptions
        $promotion->delete();
        $this->assertSame($promotion->id, $redemption->fresh()->promotion->id);
        $this->assertFalse($this->promotion($restaurant)->isLocked());
    }

    public function testDeleteRules()
    {
        $restaurant = $this->restaurant();
        $plate = $restaurant->plates()->firstOrFail();
        $promotion = $this->promotion($restaurant);
        $promotion->targets()->create(['plate_id' => $plate->id]);
        $order = $this->order($restaurant);
        DB::table('promotion_redemptions')->insert(['promotion_id' => $promotion->id, 'order_id' => $order->id, 'discount' => 1,
            'eligible_subtotal' => 10, 'served_at' => now(), 'status' => 'paid', 'created_at' => now(), 'updated_at' => now()]);

        // a promotion with redemptions is never removed for good
        try {
            DB::table('promotions')->where('id', $promotion->id)->delete();
            $this->fail('the redemption must restrict the delete');
        } catch (QueryException) {
            $this->assertDatabaseHas('promotions', ['id' => $promotion->id]);
        }
        // the order goes → its redemptions go; a dish removed for good → its targets go
        DB::table('orders')->where('id', $order->id)->delete();
        $this->assertDatabaseMissing('promotion_redemptions', ['promotion_id' => $promotion->id]);
        $other = $this->promotion($restaurant);
        DB::table('promotion_targets')->insert(['promotion_id' => $other->id, 'course' => Plate::COURSES[0]]);
        DB::table('plates')->where('id', $plate->id)->delete();
        $this->assertDatabaseMissing('promotion_targets', ['plate_id' => $plate->id]);
        // the promotion gone → its targets; the restaurant gone → its promotions; order lines keep the discount, lose the link
        $line = $this->order($restaurant);
        $kept = $restaurant->plates()->firstOrFail();
        $line->plates()->attach($kept->id, ['quantity' => 1, 'unit_price' => 10, 'options_key' => '', 'discount' => 2, 'promotion_id' => $other->id]);
        DB::table('promotions')->where('id', $other->id)->delete();
        $this->assertDatabaseMissing('promotion_targets', ['promotion_id' => $other->id]);
        $this->assertDatabaseHas('order_plate', ['order_id' => $line->id, 'discount' => 2, 'promotion_id' => null]);
        DB::table('promotions')->where('id', $promotion->id)->delete();
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));
    }

    public function testOrdersWrittenBeforeThePromotionsKeepTheirAmounts()
    {
        $order = Order::whereNotNull('demo_key')->firstOrFail();

        $this->assertNull($order->subtotal);
        $this->assertSame(0.0, $order->discount);
        $this->assertSame(0, (int) DB::table('order_plate')->where('discount', '<>', 0)->count());
    }

    public function testTheConfigOfTheSegments()
    {
        $segments = config('promotions.segments');
        $this->assertSame(array_values(array_diff(Promotion::AUDIENCES, [Promotion::ALL])), array_keys($segments));
        $this->assertSame(['min_orders' => 4, 'last_within_days' => 90], $segments['regular']);
        $this->assertSame(90, config('promotions.max_percent'));
        $this->assertSame(20, config('promotions.max_live_per_restaurant'));
        $this->assertSame(10, config('promotions.deals_limit'));
    }
}
