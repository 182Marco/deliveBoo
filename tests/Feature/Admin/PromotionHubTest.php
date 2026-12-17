<?php

namespace Tests\Feature\Admin;

use App\Plate;
use App\Promotion;
use App\Restaurant;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// The promotions of a restaurant in the partner hub (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §6, step 16):
// the list, the actions that change the status, and that every action stays on the promotions of the owner.
class PromotionHubTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $rest;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rest = Restaurant::whereNotNull('user_id')->orderBy('id')->firstOrFail();
        $this->owner = User::findOrFail($this->rest->user_id);
    }

    private function promo(array $attrs = [], ?Restaurant $at = null): Promotion
    {
        $p = new Promotion($attrs + ['name' => 'Twenty off', 'kind' => Promotion::PERCENT, 'scope' => Promotion::SCOPE_ORDER, 'value' => 20]);
        $p->restaurant_id = ($at ?? $this->rest)->id;
        $p->status = $attrs['status'] ?? Promotion::DRAFT;
        $p->save();

        return $p->fresh();
    }

    public function testTheListShowsThePromotionsWithTheirSentenceAndState()
    {
        $this->promo(['status' => Promotion::ACTIVE, 'audience' => 'lapsed']);
        $this->promo(['name' => 'Old', 'status' => Promotion::ACTIVE, 'ends_at' => now()->subDay()]);

        $this->actingAs($this->owner)->get(route('admin.promotions.index', $this->rest->slug))
            ->assertOk()->assertSee('Twenty off')->assertSee('20% off on the whole menu · for lapsed customers')
            ->assertSee('Live')->assertSee('Ended');
        $this->actingAs($this->owner)->get(route('admin.promotions.index', [$this->rest->slug, 'state' => 'expired']))
            ->assertOk()->assertSee('Old')->assertDontSee('Twenty off');
    }

    public function testASummaryNamesTheCoursesTheScheduleAndTheLimits()
    {
        $plate = Plate::where('restaurant_id', $this->rest->id)->firstOrFail();
        $p = $this->promo(['scope' => Promotion::SCOPE_ITEMS, 'weekdays' => 31, 'time_from' => '18:00', 'time_to' => '20:00', 'min_subtotal' => 30, 'max_per_customer' => 1]);
        $p->targets()->create(['course' => 'pizza']);
        $p->targets()->create(['plate_id' => $plate->id, 'excluded' => true]);

        $this->assertSame(
            '20% off on Pizza except ' . $plate->name . ' · min. order €30.00 · Mon–Fri 18:00–20:00 · once per customer',
            \App\Promotions\PromotionSummary::sentence($p->fresh('targets')),
        );
    }

    public function testActivatePauseResumeAndTheCounterOfLivePromotions()
    {
        $p = $this->promo();
        $this->actingAs($this->owner)->post(route('admin.promotions.activate', $p->id))->assertRedirect(route('admin.promotions.index', $this->rest->slug));
        $this->assertSame(Promotion::ACTIVE, $p->fresh()->status);
        $this->assertNotNull($p->fresh()->activated_at);

        $this->actingAs($this->owner)->post(route('admin.promotions.pause', $p->id));
        $this->assertSame(Promotion::PAUSED, $p->fresh()->status);
        $this->actingAs($this->owner)->post(route('admin.promotions.resume', $p->id));
        $this->assertSame(Promotion::ACTIVE, $p->fresh()->status);

        config(['promotions.max_live_per_restaurant' => 1]);
        $other = $this->promo();
        $this->actingAs($this->owner)->post(route('admin.promotions.activate', $other->id))->assertSessionHas('promotionError');
        $this->assertSame(Promotion::DRAFT, $other->fresh()->status);
    }

    public function testAnEndedPromotionCannotBeSwitchedOn()
    {
        $p = $this->promo(['ends_at' => now()->subHour()]);

        $this->actingAs($this->owner)->post(route('admin.promotions.activate', $p->id))->assertSessionHas('promotionError');
        $this->assertSame(Promotion::DRAFT, $p->fresh()->status);
    }

    public function testDuplicateCopiesTheRulesAsADraftWithoutTheHistory()
    {
        $p = $this->promo(['status' => Promotion::ACTIVE, 'scope' => Promotion::SCOPE_ITEMS]);
        $p->targets()->create(['course' => 'pizza']);
        $p->forceFill(['redemptions_count' => 4, 'discount_total' => 12])->save();

        $this->actingAs($this->owner)->post(route('admin.promotions.duplicate', $p->id));

        $copy = Promotion::where('name', 'Twenty off (copy)')->firstOrFail();
        $this->assertSame(Promotion::DRAFT, $copy->status);
        $this->assertSame(0, $copy->redemptions_count);
        $this->assertNull($copy->activated_at);
        $this->assertSame(['pizza'], $copy->targets->pluck('course')->all());
    }

    public function testDeleteRemovesAPromotionWithoutUsesAndHidesOneWithUses()
    {
        $plain = $this->promo();
        $used = $this->promo(['name' => 'Used']);
        $order = \App\Order::firstOrFail();
        \App\PromotionRedemption::unguarded(fn () => \App\PromotionRedemption::create([
            'promotion_id' => $used->id, 'order_id' => $order->id, 'restaurant_id' => $this->rest->id, 'discount' => 1,
            'eligible_subtotal' => 5, 'served_at' => now(), 'status' => 'paid',
        ]));

        $this->actingAs($this->owner)->delete(route('admin.promotions.destroy', $plain->id));
        $this->actingAs($this->owner)->delete(route('admin.promotions.destroy', $used->id));

        $this->assertNull(Promotion::withTrashed()->find($plain->id));
        $this->assertNotNull(Promotion::onlyTrashed()->find($used->id));
    }

    public function testAnotherPartnerSeesTheNotYoursPageAndChangesNothing()
    {
        $p = $this->promo();
        $stranger = User::where('role', User::RESTAURATEUR)->where('id', '!=', $this->owner->id)->firstOrFail();

        $this->actingAs($stranger)->get(route('admin.promotions.index', $this->rest->slug))->assertOk()->assertSee('belongs to another partner');
        foreach (['activate', 'pause', 'duplicate'] as $action) {
            $this->actingAs($stranger)->post(route("admin.promotions.{$action}", $p->id))->assertOk()->assertSee('This promotion belongs to another partner');
        }
        $this->actingAs($stranger)->delete(route('admin.promotions.destroy', $p->id))->assertOk();

        $this->assertSame(Promotion::DRAFT, $p->fresh()->status);
        $this->assertSame(1, Promotion::count());
    }

    public function testGuestsAndCustomersAreSentAway()
    {
        $this->get(route('admin.promotions.index', $this->rest->slug))->assertRedirect();
        $customer = User::where('role', User::CUSTOMER)->firstOrFail();
        $this->actingAs($customer)->get(route('admin.promotions.index', $this->rest->slug))->assertStatus(302);
    }
}
