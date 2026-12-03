<?php

namespace Tests\Feature\Admin;

use App\Order;
use App\Plate;
use App\Promotion;
use App\Promotions\PromotionForm;
use App\Restaurant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\SeededFixtures;
use Tests\TestCase;

// Create and edit form of the partner hub (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §6.3, step 17): server
// defaults (a POST with few fields is valid), presets, validation by kind, Zurich dates, frozen rules of a used
// promotion, the cap of live promotions, ownership and the reach endpoint.
class PromotionFormTest extends TestCase
{
    use RefreshDatabase, SeededFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
    }

    private function store(array $data, ?Restaurant $restaurant = null)
    {
        return $this->actingAs($this->owner())->post(route('admin.promotions.store', ($restaurant ?? $this->ownedRestaurant())->slug), $data);
    }

    private function latest(): Promotion
    {
        return Promotion::where('restaurant_id', $this->ownedRestaurant()->id)->with('targets')->latest('id')->firstOrFail();
    }

    public function testTheFormPagesAndTheirOwner()
    {
        $restaurant = $this->ownedRestaurant();
        $this->actingAs($this->owner())->get(route('admin.promotions.create', $restaurant->slug))
            ->assertOk()->assertViewIs('admin.promotions.form')->assertViewHas('fields', PromotionForm::DEFAULTS)
            ->assertSee('−15% on the whole menu');
        // an idea fills every field; an unknown one is ignored
        $this->get(route('admin.promotions.create', [$restaurant->slug, 'preset' => 'welcome']))
            ->assertViewHas('fields', fn ($f) => $f['kind'] === Promotion::AMOUNT_OFF && $f['audience'] === 'new' && $f['min_subtotal'] === 20)
            ->assertSee('−€5.00 on the order');
        $this->get(route('admin.promotions.create', [$restaurant->slug, 'preset' => 'nope']))->assertViewHas('preset', null);

        $this->actingAs($this->otherUser())->get(route('admin.promotions.create', $restaurant->slug))->assertViewIs('admin.notYours.promotion');
        $this->post(route('admin.promotions.store', $restaurant->slug), ['value' => 10])->assertViewIs('admin.notYours.promotion');
        $this->assertSame(0, Promotion::count());
    }

    public function testAMinimalPostTakesTheServerDefaults()
    {
        $this->store(['value' => 20])->assertRedirect()->assertSessionHas('promotionDone', '−20% on the whole menu saved as a draft.');
        $promotion = $this->latest();
        $this->assertSame([Promotion::PERCENT, Promotion::ITEMS, 20.0, 'all', Promotion::EVERY_DAY, Promotion::DRAFT, '−20% on the whole menu'],
            [$promotion->kind, $promotion->scope, $promotion->value, $promotion->audience, $promotion->weekdays, $promotion->status, $promotion->name]);
        $this->assertNull($promotion->starts_at);
        $this->assertCount(0, $promotion->targets);

        // the kind decides the default target: an amount off is on the order
        $this->store(['kind' => Promotion::AMOUNT_OFF, 'value' => 5, 'min_subtotal' => 20, 'intent' => 'activate'])
            ->assertSessionHas('promotionDone', '−€5.00 on the order is active.');
        $promotion = $this->latest();
        $this->assertSame([Promotion::ORDER, Promotion::ACTIVE], [$promotion->scope, $promotion->status]);
        $this->assertNotNull($promotion->activated_at);
    }

    // §6.4 S1: hub → Promotions → «Activate» on an idea, one page change
    public function testAnIdeaOfTheListActivatesInOneClick()
    {
        $restaurant = $this->ownedRestaurant();
        $this->actingAs($this->owner())->get(route('admin.promotions.index', $restaurant->slug))
            ->assertOk()->assertViewHas('ideas', fn ($ideas) => array_keys($ideas) === array_keys(PromotionForm::PRESETS) && $ideas['special'] === null)
            ->assertSee('name="preset" value="welcome"', false)->assertDontSee('name="preset" value="special"', false)
            ->assertSee('New customers · min. order €20.00 · 1 per customer');

        $this->store(['preset' => 'welcome', 'intent' => 'activate'])->assertSessionHas('promotionDone', 'Welcome new customers −€5 (min €20) is active.');
        $promotion = $this->latest();
        $this->assertSame([Promotion::AMOUNT_OFF, Promotion::ORDER, 5.0, 'new', 20.0, 1, Promotion::ACTIVE],
            [$promotion->kind, $promotion->scope, $promotion->value, $promotion->audience, $promotion->min_subtotal, $promotion->max_per_customer, $promotion->status]);

        // the lunch idea keeps its days and hours; sent fields still win over the idea
        $this->store(['preset' => 'lunch', 'value' => 12, 'name' => 'Office lunch']);
        $promotion = $this->latest();
        $this->assertSame('Office lunch', $promotion->name);
        $this->assertSame([12.0, 0b0011111, '11:00', Promotion::DRAFT], [$promotion->value, $promotion->weekdays, substr($promotion->time_from, 0, 5), $promotion->status]);
        // an unknown idea is the plain default
        $this->store(['preset' => 'nope']);
        $this->assertSame([15.0, Promotion::EVERY_DAY, '−15% on the whole menu'], [$this->latest()->value, $this->latest()->weekdays, $this->latest()->name]);
    }

    public function testEveryFieldOfTheFullForm()
    {
        $restaurant = $this->ownedRestaurant();
        $course = $restaurant->plates()->whereNotNull('course')->value('course');
        $this->store([
            '_form' => 1, 'kind' => 'percent', 'value' => '15', 'target' => 'courses', 'courses' => [$course], 'exclude' => ['water'],
            'audience' => 'lapsed', 'audience_params' => ['after_days' => 30, 'min_orders' => 2, 'before_days' => 365],
            'starts_on' => '2026-03-29', 'ends_on' => '2026-12-31', 'weekdays' => [0, 1, 2, 3, 4], 'time_from' => '18:00', 'time_to' => '20:00',
            'min_subtotal' => '30', 'min_items' => '2', 'stackable' => '1', 'max_redemptions' => '100', 'max_per_customer' => '1', 'budget' => '250',
            'name' => 'Pizza nights', 'intent' => 'draft',
        ])->assertSessionHasNoErrors();

        $p = $this->latest();
        $this->assertSame('Pizza nights', $p->name);
        $this->assertSame(['after_days' => 30, 'min_orders' => 2, 'before_days' => 365], $p->audience_params);
        // Zurich days: the start is midnight of the change to summer time, the end the midnight after the last day
        $this->assertSame('2026-03-28 23:00:00', $p->starts_at->utc()->toDateTimeString());
        $this->assertSame('2026-12-31 23:00:00', $p->ends_at->utc()->toDateTimeString());
        $this->assertSame([31, '18:00', '20:00', 30.0, 2, true, 100, 1, 250.0],
            [$p->weekdays, substr($p->time_from, 0, 5), substr($p->time_to, 0, 5), $p->min_subtotal, $p->min_items, $p->stackable, $p->max_redemptions, $p->max_per_customer, $p->budget]);
        $this->assertEqualsCanonicalizing([[$course, false], ['water', true]], $p->targets->map(fn ($t) => [$t->course, $t->excluded])->all());

        // and back: the edit form shows the same fields
        $fields = PromotionForm::fromPromotion($p->load('targets.plate'));
        $this->assertSame(['courses', [$course], ['water'], '2026-03-29', '2026-12-31', [0, 1, 2, 3, 4]],
            [$fields['target'], $fields['courses'], $fields['exclude'], $fields['starts_on'], $fields['ends_on'], $fields['weekdays']]);
    }

    public function testValidationByKind()
    {
        $restaurant = $this->ownedRestaurant();
        $plate = $restaurant->plates()->orderBy('price')->firstOrFail();
        $other = Plate::where('restaurant_id', $this->otherRestaurant()->id)->firstOrFail();

        $this->store(['value' => 95])->assertSessionHasErrors('value');
        $this->store(['kind' => 'amount_off', 'value' => 5])->assertSessionHasErrors('min_subtotal');
        $this->store(['kind' => 'amount_off', 'value' => 5, 'min_subtotal' => 5])->assertSessionHasErrors('min_subtotal');
        $this->store(['kind' => 'amount_off', 'value' => 5, 'min_subtotal' => 20, 'target' => 'menu'])->assertSessionHasErrors('target');
        $this->store(['kind' => 'special_price', 'value' => 3])->assertSessionHasErrors('plates');
        $this->store(['kind' => 'special_price', 'value' => $plate->price, 'plates' => [$plate->id]])->assertSessionHasErrors('value');
        $this->store(['kind' => 'special_price', 'value' => 1, 'plates' => [$other->id]])->assertSessionHasErrors('plates.0');
        $this->store(['target' => 'courses'])->assertSessionHasErrors('courses');
        $this->store(['target' => 'courses', 'courses' => ['tasting_menu_x']])->assertSessionHasErrors('courses.0');
        $this->store(['_form' => 1, 'value' => 10])->assertSessionHasErrors('weekdays');
        $this->store(['time_from' => '18:00'])->assertSessionHasErrors('time_to');
        $this->store(['time_from' => '18:00', 'time_to' => '18:00'])->assertSessionHasErrors('time_to');
        $this->store(['starts_on' => '2026-12-10', 'ends_on' => '2026-12-01'])->assertSessionHasErrors('ends_on');
        $this->store(['ends_on' => now(Restaurant::TIMEZONE)->subDay()->toDateString(), 'intent' => 'activate'])->assertSessionHasErrors('ends_on');
        $this->store(['audience' => 'lapsed', 'audience_params' => ['share' => 10]])->assertSessionHasErrors('audience_params.share');
        $this->store(['audience' => 'top_spenders', 'audience_params' => ['share' => 0]])->assertSessionHasErrors('audience_params.share');
        $this->assertSame(0, Promotion::count());

        $this->store(['kind' => 'special_price', 'value' => round($plate->price / 2, 2), 'plates' => [$plate->id]])->assertSessionHasNoErrors();
        $this->assertSame([$plate->id], $this->latest()->targets->pluck('plate_id')->all());
    }

    public function testEditAndTheCapOfLivePromotions()
    {
        config(['promotions.max_live_per_restaurant' => 1]);
        $this->store(['value' => 20, 'intent' => 'activate']);
        $first = $this->latest();
        $this->store(['value' => 10, 'intent' => 'activate'])->assertSessionHas('promotionError')->assertSessionHas('promotionDone');
        $second = $this->latest();
        $this->assertSame(Promotion::DRAFT, $second->status);

        $this->get(route('admin.promotions.edit', $second->id))->assertOk()->assertViewIs('admin.promotions.form')->assertSee('Save draft');
        $this->put(route('admin.promotions.update', $first->id), ['value' => 25, 'name' => '', 'intent' => 'save'])->assertSessionHas('promotionDone', '−25% on the whole menu saved.');
        $first->refresh();
        $this->assertSame([25.0, Promotion::ACTIVE, '−25% on the whole menu'], [$first->value, $first->status, $first->name]);

        $this->actingAs($this->otherUser())->put(route('admin.promotions.update', $first->id), ['value' => 50])->assertViewIs('admin.notYours.promotion');
        $this->get(route('admin.promotions.edit', $first->id))->assertViewIs('admin.notYours.promotion');
        $this->assertSame(25.0, $first->fresh()->value);
    }

    public function testAUsedPromotionKeepsItsRules()
    {
        $restaurant = $this->ownedRestaurant();
        $this->store(['value' => 20, 'audience' => 'regular', 'intent' => 'activate']);
        $promotion = $this->latest();
        $order = new Order(['price' => 20, 'customer_name' => 'Pia', 'customer_lastName' => 'Person', 'customer_email' => 'pia@example.org',
            'customer_phone' => '044', 'customer_address' => 'Seestrasse 1', 'restaurant_id' => $restaurant->id]);
        $order->status = Order::PAID;
        $order->save();
        DB::table('promotion_redemptions')->insert(['promotion_id' => $promotion->id, 'order_id' => $order->id, 'restaurant_id' => $restaurant->id,
            'discount' => 4, 'eligible_subtotal' => 20, 'served_at' => now(), 'status' => 'paid', 'created_at' => now(), 'updated_at' => now()]);

        $this->get(route('admin.promotions.edit', $promotion->id))->assertSee('only the name, the end date and the limits can change');
        $end = now(Restaurant::TIMEZONE)->addMonth()->toDateString();
        $this->put(route('admin.promotions.update', $promotion->id), [
            'kind' => 'amount_off', 'value' => 50, 'audience' => 'all', 'target' => 'order', 'min_subtotal' => 100,
            'name' => 'Renamed', 'ends_on' => $end, 'max_redemptions' => 10, 'budget' => 99, 'intent' => 'save',
        ])->assertSessionHasNoErrors();

        $promotion->refresh();
        $this->assertSame([Promotion::PERCENT, 20.0, 'regular', Promotion::ITEMS, null], [$promotion->kind, $promotion->value, $promotion->audience, $promotion->scope, $promotion->min_subtotal]);
        $this->assertSame(['Renamed', 10, 99.0], [$promotion->name, $promotion->max_redemptions, $promotion->budget]);
        $this->assertSame(Carbon::parse($end, Restaurant::TIMEZONE)->addDay()->startOfDay()->utc()->toDateTimeString(), $promotion->ends_at->utc()->toDateTimeString());
    }

    public function testReachGivesOnlyNumbers()
    {
        $restaurant = $this->ownedRestaurant();
        $json = $this->actingAs($this->owner())->getJson(route('admin.promotions.reach', $restaurant->slug))->assertOk()->json('segments');
        $this->assertSame(\App\Promotions\Audience::SEGMENTS, array_keys($json));
        foreach ($json as $segment => $data) {
            $this->assertSame(['count', 'cutoff'], array_keys($data), $segment);
            $this->assertIsInt($data['count']);
        }
        $this->assertGreaterThan(0, $json['new']['count']);

        // own parameters of one segment: a wider window never counts fewer customers
        $wide = $this->getJson(route('admin.promotions.reach', [$restaurant->slug, 'audience' => 'lapsed', 'params' => ['after_days' => 1, 'before_days' => 3650, 'min_orders' => 1]]))
            ->json('segments.lapsed.count');
        $this->assertGreaterThanOrEqual($json['lapsed']['count'], $wide);

        $this->actingAs($this->otherUser())->getJson(route('admin.promotions.reach', $restaurant->slug))->assertForbidden();
    }
}
