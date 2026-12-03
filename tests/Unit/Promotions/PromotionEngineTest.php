<?php

namespace Tests\Unit\Promotions;

use App\Plate;
use App\Promotion;
use App\PromotionTarget;
use App\Promotions\Customer;
use App\Promotions\PromotionEngine;
use App\Promotions\Quote;
use App\Restaurant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Tests\TestCase;

// The rules of the promotion engine (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §2.3), on models that are never
// saved: the engine is pure, the promotions are passed in. Monday 2026-12-07 12:00 UTC = 13:00 in Zurich.
class PromotionEngineTest extends TestCase
{
    private const NOW = '2026-12-07 12:00:00';

    private Restaurant $restaurant;

    private int $nextId = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->restaurant = (new Restaurant)->forceFill(['id' => 900]);
    }

    private function plate(int $id, float $price, string $course = 'main', int $restaurant = 900): Plate
    {
        return (new Plate)->forceFill(['id' => $id, 'price' => $price, 'course' => $course, 'restaurant_id' => $restaurant]);
    }

    private function promo(array $values, array $targets = []): Promotion
    {
        $promotion = (new Promotion)->forceFill($values + [
            'id' => $this->nextId++, 'restaurant_id' => 900, 'name' => 'Promo', 'kind' => Promotion::PERCENT, 'scope' => Promotion::ITEMS,
            'value' => 10, 'audience' => Promotion::ALL, 'stackable' => false, 'weekdays' => Promotion::EVERY_DAY,
            'status' => Promotion::ACTIVE, 'redemptions_count' => 0, 'discount_total' => 0,
        ]);
        $promotion->setRelation('targets', new Collection(array_map(fn ($t) => (new PromotionTarget)->forceFill($t + ['plate_id' => null, 'course' => null, 'excluded' => false]), $targets)));

        return $promotion;
    }

    /** @param list<array{0: Plate, 1: int, 2?: float}> $lines plate, quantity, unit price with extras */
    private function quote(array $lines, array $promotions, ?Customer $customer = null, string $servedAt = self::NOW): Quote
    {
        $rows = array_map(fn ($l) => PromotionEngine::line("l{$l[0]->id}", $l[0], $l[1], $l[2] ?? (float) $l[0]->price), $lines);

        return PromotionEngine::quote($this->restaurant, $rows, CarbonImmutable::parse($servedAt, 'UTC'), $customer ?? Customer::guest(),
            CarbonImmutable::parse(self::NOW, 'UTC'), new Collection($promotions));
    }

    public function testPercentOnTheDishWithoutExtrasRoundedHalfUp()
    {
        // 12.35 × 15 % = 1.8525 → 1.85; extras (+2.00) stay at full price
        $quote = $this->quote([[$this->plate(1, 12.35), 3, 14.35]], [$this->promo(['value' => 15])]);

        $line = $quote->toArray()['lines'][0];
        $this->assertSame(14.35, $line['unit_price']);
        $this->assertSame(1.85, $line['unit_discount']);
        $this->assertSame(5.55, $line['discount']);
        $this->assertSame(37.5, $line['total']);
        $this->assertSame(['subtotal' => 43.05, 'discount' => 5.55, 'total' => 37.5],
            array_intersect_key($quote->toArray(), array_flip(['subtotal', 'discount', 'total'])));
        // .5 of a cent goes up: 10.50 × 5 % = 0.525 → 0.53
        $this->assertSame(53, $this->quote([[$this->plate(2, 10.50), 1]], [$this->promo(['value' => 5])])->lineDiscount);
    }

    public function testSpecialPriceNeverBelowZeroAndExtrasOnTop()
    {
        $special = $this->promo(['kind' => Promotion::SPECIAL_PRICE, 'value' => 7.9]);
        $quote = $this->quote([[$this->plate(1, 10), 2, 11.5], [$this->plate(2, 6), 1]], [$special]);

        $this->assertSame(210, $quote->line('l1')['unit_discount']);
        // a dish already cheaper than the special price: no discount
        $this->assertSame(0, $quote->line('l2')['unit_discount']);
        $this->assertNull($quote->line('l2')['promotion_id']);
        $this->assertSame((1150 - 210) * 2 + 600, $quote->total());
    }

    public function testOnePromotionPerLineTheLargestTieLowestId()
    {
        $a = $this->promo(['value' => 10, 'name' => 'A']);
        $b = $this->promo(['value' => 20, 'name' => 'B'], [['plate_id' => 1]]);
        $c = $this->promo(['value' => 20, 'name' => 'C'], [['plate_id' => 1]]);
        $quote = $this->quote([[$this->plate(1, 10), 1], [$this->plate(2, 10), 1]], [$c, $b, $a]);

        $this->assertSame($b->id, $quote->line('l1')['promotion_id']);
        $this->assertSame($a->id, $quote->line('l2')['promotion_id']);
        $this->assertSame(300, $quote->discount());
        $this->assertSame([['id' => $a->id, 'label' => 'A', 'amount' => 1.0], ['id' => $b->id, 'label' => 'B', 'amount' => 2.0]], $quote->toArray()['applied']);
    }

    public function testTargetsCoursesAndExclusions()
    {
        $drinksOut = $this->promo(['value' => 50], [['course' => 'drink', 'excluded' => true], ['plate_id' => 3, 'excluded' => true]]);
        $quote = $this->quote([[$this->plate(1, 10), 1], [$this->plate(2, 4, 'drink'), 1], [$this->plate(3, 8), 1]], [$drinksOut]);
        $this->assertSame([500, 0, 0], array_column($quote->lines, 'unit_discount'));

        $starters = $this->promo(['value' => 50], [['course' => 'starter']]);
        $this->assertSame([0, 300], array_column($this->quote([[$this->plate(1, 10), 1], [$this->plate(2, 6, 'starter'), 1]], [$starters])->lines, 'unit_discount'));

        // a dish of another restaurant (a target written by mistake) is never discounted
        $stranger = $this->promo(['value' => 50], [['plate_id' => 7]]);
        $this->assertSame(0, $this->quote([[$this->plate(7, 10, 'main', 901), 1]], [$stranger])->discount());
        // a promotion of another restaurant is ignored
        $this->assertSame(0, $this->quote([[$this->plate(1, 10), 1]], [$this->promo(['restaurant_id' => 901])])->discount());
    }

    public function testOrderPromotionsAmountOffCappedAndPercentAfterLines()
    {
        $off = $this->promo(['kind' => Promotion::AMOUNT_OFF, 'scope' => Promotion::ORDER, 'value' => 50]);
        $quote = $this->quote([[$this->plate(1, 12), 2]], [$off]);
        $this->assertSame(2400, $quote->orderDiscount, 'never more than the eligible subtotal');
        $this->assertSame(0, $quote->total());

        // stackable on both sides: 10 % on the dish, then 10 % of what is left
        $line = $this->promo(['value' => 10, 'stackable' => true]);
        $order = $this->promo(['scope' => Promotion::ORDER, 'value' => 10, 'stackable' => true]);
        $quote = $this->quote([[$this->plate(1, 20), 1]], [$line, $order]);
        $this->assertSame([200, 180, $order->id], [$quote->lineDiscount, $quote->orderDiscount, $quote->orderPromotionId]);
    }

    public function testNotStackableTheLargerAlternativeWins()
    {
        $line = $this->promo(['value' => 30]);
        $small = $this->promo(['scope' => Promotion::ORDER, 'kind' => Promotion::AMOUNT_OFF, 'value' => 2]);
        $quote = $this->quote([[$this->plate(1, 20), 1]], [$line, $small]);
        $this->assertSame([600, 0, null], [$quote->lineDiscount, $quote->orderDiscount, $quote->orderPromotionId]);

        $big = $this->promo(['scope' => Promotion::ORDER, 'kind' => Promotion::AMOUNT_OFF, 'value' => 9]);
        $quote = $this->quote([[$this->plate(1, 20), 1]], [$line, $big]);
        $this->assertSame([0, 900, $big->id], [$quote->lineDiscount, $quote->orderDiscount, $quote->orderPromotionId]);
        // a tie keeps the lines only
        $same = $this->promo(['scope' => Promotion::ORDER, 'kind' => Promotion::AMOUNT_OFF, 'value' => 6]);
        $this->assertNull($this->quote([[$this->plate(1, 20), 1]], [$line, $same])->orderPromotionId);
    }

    public function testConditionsGiveHints()
    {
        $min = $this->promo(['min_subtotal' => 30]);
        $items = $this->promo(['min_items' => 3]);
        $quote = $this->quote([[$this->plate(1, 12.5), 2]], [$min, $items]);

        $this->assertSame(0, $quote->discount());
        $this->assertSame([
            ['id' => $min->id, 'code' => 'min_subtotal', 'params' => ['missing' => 5.0]],
            ['id' => $items->id, 'code' => 'min_items', 'params' => ['missing' => 1]],
        ], $quote->hints);
        $this->assertSame(375, $this->quote([[$this->plate(1, 12.5), 3]], [$items])->lineDiscount);
    }

    public function testLimitsBudgetAndCustomerUses()
    {
        $full = $this->promo(['max_redemptions' => 5, 'redemptions_count' => 5]);
        $this->assertSame(0, $this->quote([[$this->plate(1, 10), 1]], [$full])->discount());

        // 3.00 of budget left: a 4.00 discount is not applied at all, a 2.00 one is
        $budget = $this->promo(['value' => 20, 'budget' => 50, 'discount_total' => 47]);
        $this->assertSame(0, $this->quote([[$this->plate(1, 10), 2]], [$budget])->discount());
        $this->assertSame(200, $this->quote([[$this->plate(1, 10), 1]], [$budget])->discount());
        // dropping the promotion over budget leaves the line to the next one
        $other = $this->promo(['value' => 5]);
        $quote = $this->quote([[$this->plate(1, 10), 2]], [$budget, $other]);
        $this->assertSame([$other->id, 100], [$quote->line('l1')['promotion_id'], $quote->discount()]);

        $once = $this->promo(['max_per_customer' => 1]);
        $this->assertSame(100, $this->quote([[$this->plate(1, 10), 1]], [$once], new Customer([], [$once->id => 0]))->discount());
        $this->assertSame(0, $this->quote([[$this->plate(1, 10), 1]], [$once], new Customer([], [$once->id => 1]))->discount());
    }

    public function testAudienceAndStatus()
    {
        $regulars = $this->promo(['audience' => 'regular']);
        $line = [[$this->plate(1, 10), 1]];

        $guest = $this->quote($line, [$regulars]);
        $this->assertSame(0, $guest->discount());
        $this->assertSame([['id' => $regulars->id, 'code' => 'login', 'params' => []]], $guest->hints);
        $this->assertSame([], $this->quote($line, [$regulars], new Customer(['lapsed']))->hints, 'no hint for a customer outside the segment');
        $this->assertSame(100, $this->quote($line, [$regulars], new Customer(['regular', 'frequent']))->discount());

        foreach ([['status' => Promotion::PAUSED], ['status' => Promotion::DRAFT], ['deleted_at' => self::NOW]] as $values) {
            $this->assertSame(0, $this->quote($line, [$this->promo($values)])->discount());
        }
        // a kind that does not fit its scope is ignored
        $this->assertSame(0, $this->quote($line, [$this->promo(['kind' => Promotion::AMOUNT_OFF, 'scope' => Promotion::ITEMS])])->discount());
    }

    public function testCalendarOnServedAtAndExpiryBeforeDeparture()
    {
        // lunch 11:30–14:30 in Zurich, weekdays only
        $lunch = $this->promo(['time_from' => '11:30', 'time_to' => '14:30', 'weekdays' => 0b0011111]);
        $line = [[$this->plate(1, 10), 1]];
        $this->assertSame(100, $this->quote($line, [$lunch])->discount());
        // the order leaves at 15:00 in Zurich: no discount, even if it was paid during lunch
        $this->assertSame(0, $this->quote($line, [$lunch], null, '2026-12-07 14:00:00')->discount());
        // Saturday lunch
        $this->assertSame(0, $this->quote($line, [$lunch], null, '2026-12-12 12:00:00')->discount());

        $ending = $this->promo(['ends_at' => CarbonImmutable::parse('2026-12-07 18:00:00', 'UTC')]);
        $quote = $this->quote($line, [$ending], null, '2026-12-08 09:00:00');
        $this->assertSame(0, $quote->discount());
        $this->assertSame([['id' => $ending->id, 'code' => 'expires_before_departure', 'params' => ['ends_at' => '2026-12-07T18:00:00Z']]], $quote->hints);
    }

    public function testDeterministic()
    {
        $promotions = [$this->promo(['value' => 12.5]), $this->promo(['scope' => Promotion::ORDER, 'value' => 7, 'stackable' => true]),
            $this->promo(['kind' => Promotion::SPECIAL_PRICE, 'value' => 3.33], [['course' => 'dessert']])];
        $lines = [[$this->plate(1, 13.9), 2, 15.4], [$this->plate(2, 4.5, 'dessert'), 3], [$this->plate(3, 2.2, 'drink'), 1]];

        $first = $this->quote($lines, $promotions)->toArray();
        $this->assertSame($first, $this->quote($lines, array_reverse($promotions))->toArray());
        $this->assertSame(round(15.4 * 2 + 4.5 * 3 + 2.2, 2), $first['subtotal']);
        $this->assertEqualsWithDelta($first['total'], $first['subtotal'] - $first['discount'], 0.001);
    }
}
