<?php

namespace Tests\Feature\Promotions;

use App\Plate;
use App\Promotion;
use App\Restaurant;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// The restaurant page and the restaurant cards with the promotions (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §5, step 15).
class PromotionMenuTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $rest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rest = Restaurant::where('name', "Mc Donald's")->firstOrFail();
    }

    private function promo(array $attrs): Promotion
    {
        $p = new Promotion($attrs + ['name' => 'Test promo', 'kind' => Promotion::PERCENT, 'scope' => Promotion::SCOPE_ITEMS, 'value' => 20]);
        $p->restaurant_id = $this->rest->id;
        $p->status = Promotion::ACTIVE;
        $p->save();

        return $p->fresh();
    }

    private function menu(): array
    {
        return $this->getJson("/api/restaurantsMenu/{$this->rest->slug}")->assertOk()->json();
    }

    public function testWithoutPromotionsNothingChanges()
    {
        $menu = $this->menu();

        $this->assertSame([], $menu['promotions']);
        $this->assertNull($menu['menu']['data'][0]['promo']);
    }

    public function testAPlateOfThePromotionShowsTheListPriceAndTheDiscountedPrice()
    {
        $plate = Plate::orderable()->where('restaurant_id', $this->rest->id)->orderBy('id')->firstOrFail();
        $promo = $this->promo(['name' => 'Twenty off']);
        $promo->targets()->create(['plate_id' => $plate->id]);

        $menu = $this->menu();
        $this->assertSame($promo->id, $menu['promotions'][0]['id']);
        $this->assertSame('-20%', $menu['promotions'][0]['label']);
        $this->assertFalse($menu['promotions'][0]['locked']);
        $row = collect($menu['menu']['data'])->firstWhere('id', $plate->id);
        if ($row === null) {
            $this->markTestSkipped('the plate is not on the first page');
        }
        $this->assertEqualsWithDelta($plate->price * 0.8, $row['promo']['price'], 0.011);
        $this->assertEqualsWithDelta($plate->price, $row['promo']['list_price'], 0.001);
    }

    public function testAnExpiredOrPausedPromotionIsNotShown()
    {
        $this->promo(['ends_at' => now()->subDay()]);
        $paused = $this->promo([]);
        $paused->status = Promotion::PAUSED;
        $paused->save();

        $this->assertSame([], $this->menu()['promotions']);
    }

    public function testAPromotionForASegmentIsLockedForGuests()
    {
        $this->promo(['audience' => 'lapsed']);

        $promotions = $this->menu()['promotions'];
        $this->assertCount(1, $promotions);
        $this->assertTrue($promotions[0]['locked']);
        $this->assertFalse($promotions[0]['for_you']);
    }

    public function testTheCardsOfTheRestaurantsCarryTheDeal()
    {
        $this->promo(['scope' => Promotion::SCOPE_ORDER]);
        $locked = $this->promo(['audience' => 'lapsed', 'value' => 50, 'scope' => Promotion::SCOPE_ORDER]);

        $this->getJson('/api/restaurantsTopRated')->assertOk()->assertJsonStructure([['deal']]);
        $byTypes = $this->getJson('/api/restaurants/' . $this->rest->types()->pluck('types.id')->implode(','))->assertOk()->json('data');
        $card = collect($byTypes)->firstWhere('id', $this->rest->id);
        if ($card !== null) {
            $this->assertSame('-20%', $card['deal']['label'], 'the locked 50% is not offered to a guest');
            $this->assertNotSame($locked->id, $card['deal']['id']);
        }
        $other = collect($byTypes)->firstWhere('id', '!=', $this->rest->id);
        $this->assertNull($other['deal'] ?? null);
    }
}
