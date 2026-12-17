<?php

namespace Tests\Feature\Admin;

use App\Order;
use App\Plate;
use App\Promotion;
use App\PromotionRedemption;
use App\Restaurant;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Create and edit of a promotion in the partner hub (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §6.3, step 17).
class PromotionFormTest extends TestCase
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

    private function store(array $data = [])
    {
        return $this->actingAs($this->owner)->post(route('admin.promotions.store', $this->rest->slug), $data);
    }

    private function plates(int $n = 2)
    {
        return Plate::where('restaurant_id', $this->rest->id)->orderBy('id')->take($n)->get();
    }

    public function testThePageOpensWithAPresetFilledIn()
    {
        $this->actingAs($this->owner)->get(route('admin.promotions.create', [$this->rest->slug, 'preset' => 'happy']))
            ->assertOk()->assertSee('value="18:00"', false)->assertSee('value="20:00"', false)->assertSee('Happy hour 18–20');
        $this->actingAs($this->owner)->get(route('admin.promotions.create', $this->rest->slug))->assertOk()->assertSee('value="15"', false);
    }

    public function testAnEmptyFormTakesTheServerDefaults()
    {
        $this->store()->assertRedirect(route('admin.promotions.index', $this->rest->slug));

        $p = Promotion::firstOrFail();
        $this->assertSame([Promotion::PERCENT, 15.0, Promotion::SCOPE_ITEMS, 'all', 127, Promotion::DRAFT], [$p->kind, $p->value, $p->scope, $p->audience, $p->weekdays, $p->status]);
        $this->assertSame($this->rest->id, $p->restaurant_id);
        $this->assertSame(0, $p->targets()->count());
        $this->assertSame('15% off on the whole menu', $p->name);
    }

    public function testActivateWritesTheDatesAndDaysAndGoesLive()
    {
        $this->store(['action' => 'activate', 'name' => 'Dinner', 'value' => 10, 'ends_on' => '2030-12-31', 'starts_on' => '2030-12-01',
            'weekdays' => [0, 1, 2, 3, 4], 'time_from' => '18:00', 'time_to' => '20:00', 'audience' => 'lapsed',
            'min_subtotal' => '30', 'max_per_customer' => 1, 'stackable' => 1]);

        $p = Promotion::firstOrFail();
        $this->assertSame(Promotion::ACTIVE, $p->status);
        $this->assertSame('Dinner', $p->name);
        $this->assertSame('2030-11-30 23:00:00', $p->starts_at->utc()->format('Y-m-d H:i:s'), 'the day starts at midnight of Zurich');
        $this->assertSame('2030-12-31 23:00:00', $p->ends_at->utc()->format('Y-m-d H:i:s'), 'the last day is included');
        $this->assertSame(31, $p->weekdays);
        $this->assertSame(['lapsed', 30.0, 1, true], [$p->audience, $p->min_subtotal, $p->max_per_customer, $p->stackable]);
    }

    public function testCoursesDishesAndDrinksBecomeTargets()
    {
        [$a, $b] = $this->plates();
        $this->store(['target' => 'courses', 'courses' => ['pizza', 'burger']]);
        $this->store(['target' => 'plates', 'plates' => [$a->id, $b->id]]);
        $this->store(['target' => 'all', 'exclude_drinks' => 1]);

        [$courses, $plates, $drinks] = Promotion::orderBy('id')->get()->all();
        $this->assertEqualsCanonicalizing(['pizza', 'burger'], $courses->targets->pluck('course')->all());
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $plates->targets->pluck('plate_id')->all());
        $this->assertCount(count(Plate::DRINK_COURSES), $drinks->targets->where('excluded', true));
    }

    public function testASpecialPriceNeedsDishesOfThisRestaurant()
    {
        $this->store(['kind' => 'special_price', 'value' => 5, 'target' => 'plates'])->assertSessionHasErrors('plates');
        $foreign = Plate::where('restaurant_id', '!=', $this->rest->id)->firstOrFail();
        $this->store(['kind' => 'special_price', 'value' => 5, 'target' => 'plates', 'plates' => [$foreign->id]])->assertSessionHasErrors('plates');
        $this->assertSame(0, Promotion::count());

        $own = $this->plates(1)[0];
        $this->store(['kind' => 'special_price', 'value' => 5, 'target' => 'plates', 'plates' => [$own->id]])->assertSessionHasNoErrors();
        $this->assertSame(Promotion::SPECIAL_PRICE, Promotion::firstOrFail()->kind);
    }

    public function testValuesAndDatesAreChecked()
    {
        $this->store(['value' => 95])->assertSessionHasErrors('value');
        $this->store(['value' => 0])->assertSessionHasErrors('value');
        $this->store(['kind' => 'amount_off', 'value' => 95])->assertSessionHasNoErrors();
        $this->store(['starts_on' => '2030-02-02', 'ends_on' => '2030-02-01'])->assertSessionHasErrors('ends_on');
        $this->store(['time_from' => '18:00'])->assertSessionHasErrors('time_to');
        $this->store(['time_from' => '18:00', 'time_to' => '18:00'])->assertSessionHasErrors('time_to');
        $this->store(['weekdays' => []])->assertSessionHasErrors('weekdays');
        $this->store(['audience' => 'vip'])->assertSessionHasErrors('audience');
        $this->assertSame(1, Promotion::count());
        $this->assertSame(Promotion::SCOPE_ORDER, Promotion::firstOrFail()->scope, 'euros off act on the order');
    }

    public function testEditChangesTheRulesOfAPromotionNotYetUsed()
    {
        $this->store(['value' => 10, 'target' => 'courses', 'courses' => ['pizza']]);
        $p = Promotion::firstOrFail();

        $this->actingAs($this->owner)->get(route('admin.promotions.edit', $p->id))->assertOk()->assertSee('value="10"', false);
        $this->actingAs($this->owner)->put(route('admin.promotions.update', $p->id), ['name' => 'New name', 'value' => 25, 'target' => 'courses', 'courses' => ['burger']])
            ->assertRedirect(route('admin.promotions.index', $this->rest->slug));

        $p->refresh()->load('targets');
        $this->assertSame(['New name', 25.0], [$p->name, $p->value]);
        $this->assertSame(['burger'], $p->targets->pluck('course')->all());
    }

    public function testAUsedPromotionKeepsItsRulesAndChangesOnlyNameEndAndLimits()
    {
        $this->store(['value' => 10]);
        $p = Promotion::firstOrFail();
        PromotionRedemption::unguarded(fn () => PromotionRedemption::create([
            'promotion_id' => $p->id, 'order_id' => Order::firstOrFail()->id, 'restaurant_id' => $this->rest->id, 'discount' => 1,
            'eligible_subtotal' => 5, 'served_at' => now(), 'status' => 'paid',
        ]));

        $this->actingAs($this->owner)->get(route('admin.promotions.edit', $p->id))->assertOk()->assertSee('rules are locked')->assertDontSee('name="value"', false);
        $this->actingAs($this->owner)->put(route('admin.promotions.update', $p->id), ['name' => 'Renamed', 'value' => 80, 'audience' => 'lapsed', 'max_redemptions' => 50, 'ends_on' => '2031-01-01']);

        $p->refresh();
        $this->assertSame(['Renamed', 10.0, 'all', 50], [$p->name, $p->value, $p->audience, $p->max_redemptions]);
        $this->assertNotNull($p->ends_at);
    }

    public function testTheFormShowsHowManyCustomersEachSegmentReaches()
    {
        $this->actingAs($this->owner)->get(route('admin.promotions.create', $this->rest->slug))->assertOk()->assertSee('about ')->assertSee('for lapsed customers');
        $json = $this->actingAs($this->owner)->getJson(route('admin.promotions.reach', $this->rest->slug))->assertOk()->json();
        $this->assertArrayHasKey('lapsed', $json['counts']);
        $this->assertArrayHasKey('spend', $json);
    }

    public function testAnotherPartnerCannotOpenOrWrite()
    {
        $this->store(['name' => 'Mine']);
        $p = Promotion::firstOrFail();
        $stranger = User::where('role', User::RESTAURATEUR)->where('id', '!=', $this->owner->id)->firstOrFail();

        $this->actingAs($stranger)->get(route('admin.promotions.create', $this->rest->slug))->assertOk()->assertSee('belongs to another partner');
        $this->actingAs($stranger)->post(route('admin.promotions.store', $this->rest->slug), ['name' => 'Stolen'])->assertOk();
        $this->actingAs($stranger)->get(route('admin.promotions.edit', $p->id))->assertOk()->assertSee('This promotion belongs to another partner');
        $this->actingAs($stranger)->put(route('admin.promotions.update', $p->id), ['name' => 'Stolen'])->assertOk();
        $this->actingAs($stranger)->getJson(route('admin.promotions.reach', $this->rest->slug))->assertForbidden();

        $this->assertSame(['Mine'], Promotion::pluck('name')->all());
    }
}
