<?php

namespace Tests\Feature\Admin;

use App\Order;
use App\Promotion;
use App\Promotions\PromotionSummary;
use App\Restaurant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\SeededFixtures;
use Tests\TestCase;

// Partner hub, promotions list and actions (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §6.1–§6.2, step 16):
// ownership (PromotionPolicy), derived states and filters, KPIs from the redemptions, activate / pause / resume /
// duplicate / delete, the cap of live promotions and the sentence of PromotionSummary.
class PromotionAdminTest extends TestCase
{
    use RefreshDatabase, SeededFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
    }

    private function promotion(Restaurant $restaurant, string $status = Promotion::ACTIVE, array $values = []): Promotion
    {
        $promotion = $restaurant->promotions()->make($values + ['name' => 'Lunch deal', 'kind' => Promotion::PERCENT, 'scope' => Promotion::ITEMS, 'value' => 20]);
        $promotion->status = $status;
        $promotion->save();

        return $promotion->refresh();
    }

    private function redeem(Promotion $promotion, float $price = 40, float $discount = 5): void
    {
        $order = new Order(['price' => $price, 'customer_name' => 'Pia', 'customer_lastName' => 'Person', 'customer_email' => 'pia@example.org',
            'customer_phone' => '044', 'customer_address' => 'Seestrasse 1', 'restaurant_id' => $promotion->restaurant_id]);
        $order->status = Order::PAID;
        $order->save();
        DB::table('promotion_redemptions')->insert(['promotion_id' => $promotion->id, 'order_id' => $order->id, 'restaurant_id' => $promotion->restaurant_id,
            'discount' => $discount, 'eligible_subtotal' => $price, 'served_at' => now(), 'status' => 'paid', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function testOnlyTheOwnerSeesTheList()
    {
        $restaurant = $this->ownedRestaurant();
        $this->promotion($restaurant);

        $this->actingAs($this->owner())->get(route('admin.promotions.index', $restaurant->slug))
            ->assertOk()->assertViewIs('admin.promotions.index')->assertSee('Lunch deal')->assertSee('−20% on the whole menu');
        $this->actingAs($this->otherUser())->get(route('admin.promotions.index', $restaurant->slug))
            ->assertOk()->assertViewIs('admin.notYours.promotion')->assertDontSee('Lunch deal');
        $this->get(route('admin.promotions.index', 'no-such-place'))->assertNotFound();
        // the hub of the restaurant links the list
        $this->actingAs($this->owner())->get(route('admin.restaurants.show', $restaurant->id))
            ->assertSee(route('admin.promotions.index', $restaurant->slug));
    }

    public function testActionsOnAnotherPartnersPromotionChangeNothing()
    {
        $promotion = $this->promotion($this->ownedRestaurant(), Promotion::DRAFT);
        $this->actingAs($this->otherUser());

        foreach (['activate', 'pause', 'resume', 'duplicate'] as $action) {
            $this->post(route("admin.promotions.{$action}", $promotion->id))->assertViewIs('admin.notYours.promotion');
        }
        $this->delete(route('admin.promotions.destroy', $promotion->id))->assertViewIs('admin.notYours.promotion');

        $this->assertSame(Promotion::DRAFT, $promotion->fresh()->status);
        $this->assertSame(1, Promotion::where('restaurant_id', $promotion->restaurant_id)->count());
        $this->post(route('admin.promotions.pause', 999999))->assertNotFound();
    }

    public function testABannedOwnerManagesNothing()
    {
        $owner = $this->owner();
        $promotion = $this->promotion($this->ownedRestaurant());
        $this->assertTrue($owner->can('manage', $promotion));
        $owner->banned_at = now();
        $this->assertFalse($owner->can('manage', $promotion));
    }

    public function testActivatePauseResume()
    {
        $restaurant = $this->ownedRestaurant();
        $promotion = $this->promotion($restaurant, Promotion::DRAFT);
        $this->actingAs($this->owner())->from(route('admin.promotions.index', $restaurant->slug));

        $this->post(route('admin.promotions.activate', $promotion->id))
            ->assertRedirect(route('admin.promotions.index', $restaurant->slug))->assertSessionHas('promotionDone', 'Lunch deal is active.');
        $promotion->refresh();
        $this->assertSame(Promotion::ACTIVE, $promotion->status);
        $first = $promotion->activated_at;
        $this->assertNotNull($first);

        $this->post(route('admin.promotions.pause', $promotion->id))->assertSessionHas('promotionDone');
        $this->assertSame(Promotion::PAUSED, $promotion->fresh()->status);
        // pausing twice (stale page) leaves it as it is
        $this->post(route('admin.promotions.pause', $promotion->id))->assertSessionMissing('promotionDone');
        $this->assertSame(Promotion::PAUSED, $promotion->fresh()->status);

        $this->travel(1)->days();
        $this->post(route('admin.promotions.resume', $promotion->id))->assertSessionHas('promotionDone', 'Lunch deal is active again.');
        $promotion->refresh();
        $this->assertSame(Promotion::ACTIVE, $promotion->status);
        // activated_at = the first activation, for the real length of the campaign
        $this->assertTrue($first->equalTo($promotion->activated_at));
    }

    public function testTheCapOfLivePromotionsPerRestaurant()
    {
        config(['promotions.max_live_per_restaurant' => 2]);
        $restaurant = $this->ownedRestaurant();
        $this->promotion($restaurant);
        $this->promotion($restaurant, Promotion::ACTIVE, ['starts_at' => now()->addWeek()]);
        // expired and paused ones do not count
        $this->promotion($restaurant, Promotion::ACTIVE, ['ends_at' => now()->subDay()]);
        $this->promotion($restaurant, Promotion::PAUSED);
        $draft = $this->promotion($restaurant, Promotion::DRAFT);

        $this->actingAs($this->owner())->post(route('admin.promotions.activate', $draft->id))
            ->assertSessionHas('promotionError', 'This restaurant already has 2 live or scheduled promotions: pause one first.');
        $this->assertSame(Promotion::DRAFT, $draft->fresh()->status);
    }

    public function testDuplicateMakesADraftCopyWithTheTargets()
    {
        $restaurant = $this->ownedRestaurant();
        $plates = $restaurant->plates()->orderBy('id')->take(2)->get();
        $promotion = $this->promotion($restaurant, Promotion::ACTIVE, ['min_subtotal' => 25, 'weekdays' => 31, 'audience' => 'lapsed',
            'audience_params' => ['after_days' => 30], 'name' => str_repeat('x', 80)]);
        $promotion->targets()->create(['plate_id' => $plates[0]->id]);
        $promotion->targets()->create(['course' => 'water', 'excluded' => true]);
        // a dish removed from the menu is not copied
        $promotion->targets()->create(['plate_id' => $plates[1]->id]);
        $plates[1]->delete();
        $this->redeem($promotion);
        DB::table('promotions')->where('id', $promotion->id)->update(['redemptions_count' => 1, 'discount_total' => 5]);

        $this->actingAs($this->owner())->post(route('admin.promotions.duplicate', $promotion->id))->assertSessionHas('promotionDone');

        $copy = Promotion::where('restaurant_id', $restaurant->id)->whereKeyNot($promotion->id)->with('targets')->sole();
        $this->assertSame(Promotion::DRAFT, $copy->status);
        $this->assertSame(80, mb_strlen($copy->name));
        $this->assertStringEndsWith(' (copy)', $copy->name);
        $this->assertSame([25.0, 31, 'lapsed', ['after_days' => 30]], [$copy->min_subtotal, $copy->weekdays, $copy->audience, $copy->audience_params]);
        $this->assertSame([0, 0.0, null, null], [$copy->redemptions_count, $copy->discount_total, $copy->activated_at, $copy->demo_key]);
        $this->assertEqualsCanonicalizing(
            [[$plates[0]->id, null, false], [null, 'water', true]],
            $copy->targets->map(fn ($t) => [$t->plate_id, $t->course, $t->excluded])->all()
        );
        $this->assertFalse($copy->redemptions()->exists());
    }

    public function testDeleteIsSoftOnlyWithRedemptions()
    {
        $restaurant = $this->ownedRestaurant();
        $unused = $this->promotion($restaurant);
        $unused->targets()->create(['course' => 'pizza']);
        $used = $this->promotion($restaurant);
        $this->redeem($used);
        $this->actingAs($this->owner());

        $this->delete(route('admin.promotions.destroy', $unused->id))->assertSessionHas('promotionDone', 'Lunch deal deleted.');
        $this->assertDatabaseMissing('promotions', ['id' => $unused->id]);
        $this->assertDatabaseMissing('promotion_targets', ['promotion_id' => $unused->id]);

        $this->delete(route('admin.promotions.destroy', $used->id))->assertSessionHas('promotionDone');
        $this->assertSoftDeleted('promotions', ['id' => $used->id]);
        $this->assertDatabaseHas('promotion_redemptions', ['promotion_id' => $used->id]);
        // gone from the list
        $this->get(route('admin.promotions.index', $restaurant->slug))->assertViewHas('counts', fn ($c) => $c['all'] === 0);
    }

    public function testStatesFiltersOrderAndKpis()
    {
        $restaurant = $this->ownedRestaurant();
        $draft = $this->promotion($restaurant, Promotion::DRAFT, ['name' => 'Draft one']);
        $expired = $this->promotion($restaurant, Promotion::ACTIVE, ['name' => 'Old one', 'ends_at' => now()->subDay()]);
        $live = $this->promotion($restaurant, Promotion::ACTIVE, ['name' => 'Live one']);
        $scheduled = $this->promotion($restaurant, Promotion::ACTIVE, ['name' => 'Soon one', 'starts_at' => now()->addDay()]);
        $exhausted = $this->promotion($restaurant, Promotion::ACTIVE, ['name' => 'Empty one', 'max_redemptions' => 1]);
        $this->redeem($exhausted, 40, 8);
        $this->redeem($exhausted, 20, 4);
        DB::table('promotions')->where('id', $exhausted->id)->update(['redemptions_count' => 2]);
        $this->actingAs($this->owner());

        $response = $this->get(route('admin.promotions.index', $restaurant->slug))->assertOk();
        $this->assertSame(['all' => 5, 'live' => 1, 'scheduled' => 1, 'paused' => 0, 'draft' => 1, 'ended' => 2], $response->viewData('counts')->all());
        $this->assertSame([$live->id, $scheduled->id, $draft->id, $exhausted->id, $expired->id], $response->viewData('promotions')->getCollection()->modelKeys());
        $this->assertSame(['uses' => 2, 'discount' => 12.0, 'revenue' => 60.0], $response->viewData('kpis')[$exhausted->id]);
        $response->assertSee('€12.00')->assertSee('€60.00')->assertSee('Used up')->assertSee('Already used: the rules are locked');

        $ended = $this->get(route('admin.promotions.index', [$restaurant->slug, 'state' => 'ended']))->viewData('promotions');
        $this->assertSame([$exhausted->id, $expired->id], $ended->getCollection()->modelKeys());
        // an unknown filter shows everything
        $this->assertSame('all', $this->get(route('admin.promotions.index', [$restaurant->slug, 'state' => 'nope']))->viewData('filter'));
        $this->get(route('admin.promotions.index', [$restaurant->slug, 'state' => 'paused']))->assertSee('No promotions with this status.');
    }

    public function testTheSummarySentence()
    {
        $restaurant = $this->ownedRestaurant();
        $plates = $restaurant->plates()->orderBy('id')->take(3)->get();

        $menu = $this->promotion($restaurant, Promotion::ACTIVE, ['value' => 12.5]);
        $menu->targets()->create(['course' => 'water', 'excluded' => true]);
        $menu->targets()->create(['course' => 'beer', 'excluded' => true]);
        $this->assertSame('−12.5% on the whole menu except Water, Beer', PromotionSummary::sentence($menu));

        $courses = $this->promotion($restaurant, Promotion::ACTIVE, ['audience' => 'lapsed', 'weekdays' => 0b0011111, 'time_from' => '18:00', 'time_to' => '20:00',
            'min_subtotal' => 30, 'max_per_customer' => 1, 'ends_at' => Carbon::parse('2027-01-01 00:00', Restaurant::TIMEZONE)->utc()]);
        $courses->targets()->create(['course' => 'pizza']);
        $this->assertSame('−20% on Pizza · Lapsed customers · Mon–Fri · 18:00–20:00 · until 31 Dec 2026 · min. order €30.00 · 1 per customer',
            PromotionSummary::sentence($courses));

        $special = $this->promotion($restaurant, Promotion::ACTIVE, ['kind' => Promotion::SPECIAL_PRICE, 'value' => 8]);
        $special->targets()->create(['plate_id' => $plates[0]->id]);
        $this->assertSame(str_replace('_', ' ', $plates[0]->name).' at €8.00', PromotionSummary::sentence($special));

        $three = $this->promotion($restaurant, Promotion::ACTIVE, ['weekdays' => 0b1100101, 'stackable' => true, 'max_redemptions' => 100, 'budget' => 250, 'min_items' => 2]);
        foreach ($plates as $plate) {
            $three->targets()->create(['plate_id' => $plate->id]);
        }
        $this->assertSame('−20% on 3 dishes · Mon, Wed, Sat, Sun · from 2 items · stackable · max 100 uses · budget €250.00', PromotionSummary::sentence($three));

        $order = $this->promotion($restaurant, Promotion::ACTIVE, ['kind' => Promotion::AMOUNT_OFF, 'scope' => Promotion::ORDER, 'value' => 5, 'audience' => 'new',
            'starts_at' => Carbon::parse('2026-12-24 00:00', Restaurant::TIMEZONE)->utc()]);
        $this->assertSame('−€5.00 on the order · New customers · from 24 Dec 2026', PromotionSummary::sentence($order));

        app()->setLocale('it');
        $this->assertSame('−€5.00 sull\'ordine · Nuovi clienti · dal 24 dic 2026', PromotionSummary::sentence($order));
    }
}
