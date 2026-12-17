<?php

namespace Tests\Feature\Promotions;

use App\Promotion;
use App\Restaurant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// GET /api/deals: the offers of the home page (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §7.1, step 15).
class DealsTest extends TestCase
{
    use RefreshDatabase;

    private function promo(Restaurant $rest, array $attrs = []): Promotion
    {
        $p = new Promotion($attrs + ['name' => 'Test promo', 'kind' => Promotion::PERCENT, 'scope' => Promotion::SCOPE_ORDER, 'value' => 10]);
        $p->restaurant_id = $rest->id;
        $p->status = Promotion::ACTIVE;
        $p->save();

        return $p->fresh();
    }

    public function testNoPromotionsNoDeals()
    {
        $this->getJson('/api/deals')->assertOk()->assertExactJson(['deals' => []]);
    }

    public function testOneOfferPerRestaurantTheBiggestPercentageFirst()
    {
        [$a, $b] = Restaurant::orderBy('id')->take(2)->get()->all();
        $this->promo($a, ['value' => 10]);
        $bigger = $this->promo($a, ['value' => 30]);
        $other = $this->promo($b, ['value' => 40]);

        $deals = $this->getJson('/api/deals')->assertOk()->json('deals');

        $this->assertCount(2, $deals);
        $this->assertSame([$other->id, $bigger->id], array_column(array_column($deals, 'deal'), 'id'));
        $this->assertSame($b->slug, $deals[0]['restaurant']['slug']);
        $this->assertSame('-40%', $deals[0]['deal']['label']);
        $this->assertSame('40% off on the whole menu', $deals[0]['deal']['summary']);
    }

    public function testAPromotionOfASegmentIsNotOfferedToGuests()
    {
        $this->promo(Restaurant::orderBy('id')->firstOrFail(), ['audience' => 'lapsed']);

        $this->getJson('/api/deals')->assertOk()->assertExactJson(['deals' => []]);
    }

    public function testEndedPausedAndExhaustedPromotionsAreLeftOut()
    {
        $rest = Restaurant::orderBy('id')->firstOrFail();
        $this->promo($rest, ['ends_at' => now()->subHour()]);
        $this->promo($rest, ['max_redemptions' => 1])->forceFill(['redemptions_count' => 1])->save();
        $paused = $this->promo($rest);
        $paused->status = Promotion::PAUSED;
        $paused->save();

        $this->getJson('/api/deals')->assertOk()->assertExactJson(['deals' => []]);
    }

    public function testTheListIsLimited()
    {
        config(['promotions.deals_limit' => 2]);
        foreach (Restaurant::orderBy('id')->take(4)->get() as $rest) {
            $this->promo($rest);
        }

        $this->assertCount(2, $this->getJson('/api/deals')->json('deals'));
    }
}
