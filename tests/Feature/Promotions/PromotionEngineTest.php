<?php

namespace Tests\Feature\Promotions;

use App\Promotion;
use App\PromotionTarget;
use App\Promotions\PromotionEngine;
use App\Promotions\Quote;
use Carbon\CarbonImmutable;
use Tests\TestCase;

// The discount rules (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §2.3): pure, no database, whole cents.
class PromotionEngineTest extends TestCase
{
    private int $nextId = 1;

    /** $targets: [['plate' => id] | ['course' => 'pizza'], ... + 'excluded' => true] */
    private function promo(array $attrs, array $targets = []): Promotion
    {
        $p = (new Promotion)->forceFill($attrs + [
            'id' => $this->nextId++, 'name' => 'Promo', 'status' => Promotion::ACTIVE, 'kind' => Promotion::PERCENT,
            'scope' => Promotion::SCOPE_ITEMS, 'audience' => Promotion::ALL, 'weekdays' => Promotion::EVERY_DAY,
            'stackable' => false, 'redemptions_count' => 0, 'discount_total' => 0,
        ]);
        $p->setRelation('targets', collect(array_map(
            fn ($t) => (new PromotionTarget)->forceFill(['plate_id' => $t['plate'] ?? null, 'course' => $t['course'] ?? null, 'excluded' => $t['excluded'] ?? false]),
            $targets,
        )));

        return $p;
    }

    private function line(string $key, int $plate, float $base, int $qty = 1, string $course = 'pizza', float $extras = 0): array
    {
        return ['line' => $key, 'plate_id' => $plate, 'course' => $course, 'base' => $base, 'extras' => $extras, 'quantity' => $qty];
    }

    private function quote(array $promos, array $lines, array $segments = [], array $used = []): Quote
    {
        return (new PromotionEngine)->quote($promos, $lines, CarbonImmutable::parse('2026-12-18 12:00:00', 'UTC'), $segments, $used);
    }

    public function testWithoutPromotionsTheTotalIsTheSubtotal()
    {
        $q = $this->quote([], [$this->line('a', 1, 10.50, 2)]);

        $this->assertSame(21.0, $q->subtotal);
        $this->assertSame(0.0, $q->discount);
        $this->assertSame(21.0, $q->total);
        $this->assertSame([], $q->applied);
    }

    public function testAPercentDiscountOnTheWholeMenuAndTheLineTotalAddsUp()
    {
        $q = $this->quote([$this->promo(['value' => 20])], [$this->line('a', 1, 10, 2), $this->line('b', 2, 4, 1, 'dessert')]);

        $this->assertSame(2.0, $q->lines[0]['unit_discount']);
        $this->assertSame(4.0, $q->lines[0]['discount']);
        $this->assertSame(16.0, $q->lines[0]['total']);
        $this->assertSame(0.8, $q->lines[1]['unit_discount']);
        $this->assertSame(24.0, $q->subtotal);
        $this->assertSame(4.8, $q->discount);
        $this->assertSame(19.2, $q->total);
        $this->assertSame([['id' => 1, 'label' => 'Promo', 'amount' => 4.8, 'eligible' => 24.0]], $q->applied);
    }

    public function testThePercentIsRoundedHalfUpOnTheUnitAndMultipliedByTheQuantity()
    {
        // 15 % of 9.90 = 1.485 -> 1.49 per portion, 3 portions -> 4.47 (not 4.46 from rounding the line)
        $q = $this->quote([$this->promo(['value' => 15])], [$this->line('a', 1, 9.90, 3)]);

        $this->assertSame(1.49, $q->lines[0]['unit_discount']);
        $this->assertSame(4.47, $q->discount);
    }

    public function testTheExtrasAreNeverDiscounted()
    {
        $q = $this->quote([$this->promo(['value' => 20])], [$this->line('a', 1, 12, 1, 'pizza', 1.5)]);

        $this->assertSame(13.5, $q->lines[0]['unit_price']);
        $this->assertSame(2.4, $q->lines[0]['unit_discount'], '20 % of 12.00, not of 13.50');
        $this->assertSame(11.1, $q->total);
    }

    public function testASpecialPriceReplacesThePriceOfTheDishButNeverRaisesIt()
    {
        $special = $this->promo(['kind' => Promotion::SPECIAL_PRICE, 'value' => 9], [['plate' => 1]]);
        $q = $this->quote([$special], [$this->line('a', 1, 12), $this->line('b', 2, 8)]);

        $this->assertSame(3.0, $q->lines[0]['unit_discount']);
        $this->assertSame(0.0, $q->lines[1]['unit_discount'], 'not a target');

        $cheap = $this->quote([$this->promo(['kind' => Promotion::SPECIAL_PRICE, 'value' => 9])], [$this->line('c', 3, 7)]);
        $this->assertSame(0.0, $cheap->discount, 'a dish already cheaper than the special price');
    }

    public function testTargetsIncludeADishOrACourseAndExclusionsAlwaysWin()
    {
        $pizzaNotTheFirst = $this->promo(['value' => 10], [['course' => 'pizza'], ['plate' => 1, 'excluded' => true]]);
        $q = $this->quote([$pizzaNotTheFirst], [
            $this->line('a', 1, 10), $this->line('b', 2, 10), $this->line('c', 3, 10, 1, 'dessert'),
        ]);

        $this->assertSame([0.0, 1.0, 0.0], array_column($q->lines, 'unit_discount'));

        $everythingButDrinks = $this->promo(['value' => 10], [['course' => 'beer', 'excluded' => true]]);
        $q = $this->quote([$everythingButDrinks], [$this->line('a', 1, 10), $this->line('b', 4, 5, 1, 'beer')]);
        $this->assertSame([1.0, 0.0], array_column($q->lines, 'unit_discount'));
    }

    public function testAProductIsHitByOnePromotionOnlyTheBestOneAndTheLowestIdOnATie()
    {
        $tenPercent = $this->promo(['value' => 10]);
        $special = $this->promo(['kind' => Promotion::SPECIAL_PRICE, 'value' => 8], [['plate' => 1]]);
        $q = $this->quote([$tenPercent, $special], [$this->line('a', 1, 10), $this->line('b', 2, 10)]);

        $this->assertSame([2, 1], array_column($q->lines, 'promotion_id'), 'special price 2.00 beats 10 % = 1.00 on the first line');
        $this->assertSame(3.0, $q->discount);

        $twin = $this->promo(['value' => 10]);
        $q = $this->quote([$twin, $tenPercent], [$this->line('a', 1, 10)]);
        $this->assertLessThan($twin->id, $tenPercent->id);
        $this->assertSame($tenPercent->id, $q->lines[0]['promotion_id'], 'a tie goes to the lowest id, whatever the order');
    }

    public function testAnAmountOffActsOnTheOrderAndNeverMakesItNegative()
    {
        $five = $this->promo(['kind' => Promotion::AMOUNT_OFF, 'scope' => Promotion::SCOPE_ORDER, 'value' => 5]);

        $this->assertSame(5.0, $this->quote([$five], [$this->line('a', 1, 20)])->discount);
        $q = $this->quote([$five], [$this->line('a', 1, 3)]);
        $this->assertSame(3.0, $q->discount);
        $this->assertSame(0.0, $q->total);
    }

    public function testAPercentOnTheOrderIsTakenAfterTheLineDiscounts()
    {
        $line = $this->promo(['value' => 10, 'stackable' => true]);
        $order = $this->promo(['value' => 10, 'scope' => Promotion::SCOPE_ORDER, 'stackable' => true]);
        $q = $this->quote([$line, $order], [$this->line('a', 1, 100)]);

        $this->assertSame(10.0, $q->lines[0]['discount']);
        $this->assertSame(19.0, $q->discount, '10 on the line, then 10 % of the remaining 90');
        $this->assertSame(81.0, $q->total);
        $this->assertCount(2, $q->applied);
    }

    public function testPromotionsThatAreNotStackableDoNotAddUpAndTheBetterWins()
    {
        $lines = [$this->line('a', 1, 100)];
        $rowTen = $this->promo(['value' => 10]);
        $orderFive = $this->promo(['kind' => Promotion::AMOUNT_OFF, 'scope' => Promotion::SCOPE_ORDER, 'value' => 5]);
        $orderTwenty = $this->promo(['kind' => Promotion::AMOUNT_OFF, 'scope' => Promotion::SCOPE_ORDER, 'value' => 20]);

        $q = $this->quote([$rowTen, $orderFive], $lines);
        $this->assertSame(10.0, $q->discount, 'the line promotion alone is better than 5 off');
        $this->assertSame([1], array_column($q->applied, 'id'));

        $q = $this->quote([$rowTen, $orderTwenty], $lines);
        $this->assertSame(20.0, $q->discount, 'the order promotion alone is better');
        $this->assertSame([$orderTwenty->id], array_column($q->applied, 'id'));
        $this->assertNull($q->lines[0]['promotion_id']);
    }

    public function testAStackableOrderPromotionOnlyJoinsStackableLinePromotions()
    {
        $lines = [$this->line('a', 1, 100)];
        $rowNotStackable = $this->promo(['value' => 10]);
        $orderStackable = $this->promo(['kind' => Promotion::AMOUNT_OFF, 'scope' => Promotion::SCOPE_ORDER, 'value' => 5, 'stackable' => true]);

        $this->assertSame(10.0, $this->quote([$rowNotStackable, $orderStackable], $lines)->discount);

        $rowStackable = $this->promo(['value' => 10, 'stackable' => true]);
        $this->assertSame(15.0, $this->quote([$rowStackable, $orderStackable], $lines)->discount);
    }

    public function testAMinimumNotReachedGivesAHintWithWhatIsMissing()
    {
        $five = $this->promo(['kind' => Promotion::AMOUNT_OFF, 'scope' => Promotion::SCOPE_ORDER, 'value' => 5, 'min_subtotal' => 30]);
        $q = $this->quote([$five], [$this->line('a', 1, 20)]);

        $this->assertSame(0.0, $q->discount);
        $this->assertSame([['id' => $five->id, 'code' => 'min_subtotal', 'params' => ['missing' => 10.0]]], $q->hints);
        $this->assertSame(5.0, $this->quote([$five], [$this->line('a', 1, 30)])->discount, 'the minimum itself is enough');

        $three = $this->promo(['value' => 10, 'min_items' => 3]);
        $q = $this->quote([$three], [$this->line('a', 1, 10, 2)]);
        $this->assertSame(0.0, $q->discount);
        $this->assertSame('min_items', $q->hints[0]['code']);
        $this->assertSame(1, $q->hints[0]['params']['missing']);
    }

    public function testAMinimumOfItemsCountsOnlyTheEligibleDishes()
    {
        $pizzas = $this->promo(['value' => 10, 'min_items' => 2], [['course' => 'pizza']]);
        $q = $this->quote([$pizzas], [$this->line('a', 1, 10), $this->line('b', 2, 10, 5, 'dessert')]);

        $this->assertSame(0.0, $q->discount, 'five desserts do not count');
        $this->assertSame(1, $q->hints[0]['params']['missing']);
    }

    public function testAPromotionOverItsBudgetIsNotApplied()
    {
        $capped = $this->promo(['value' => 20, 'budget' => 10, 'discount_total' => 7]);

        $this->assertSame(0.0, $this->quote([$capped], [$this->line('a', 1, 20)])->discount, '4.00 would pass the 3.00 left');
        $this->assertSame(1.0, $this->quote([$capped], [$this->line('a', 1, 5)])->discount, '1.00 fits');
    }

    public function testAPromotionOverItsBudgetLeavesTheOthersToTheLine()
    {
        $capped = $this->promo(['value' => 50, 'budget' => 1]);
        $plain = $this->promo(['value' => 10]);
        $q = $this->quote([$capped, $plain], [$this->line('a', 1, 20)]);

        $this->assertSame($plain->id, $q->lines[0]['promotion_id']);
        $this->assertSame(2.0, $q->discount);
    }

    public function testTheLimitsOfTheCampaignAndOfTheCustomerStopThePromotion()
    {
        $line = [$this->line('a', 1, 10)];
        $this->assertSame(0.0, $this->quote([$this->promo(['value' => 10, 'max_redemptions' => 5, 'redemptions_count' => 5])], $line)->discount);

        $once = $this->promo(['value' => 10, 'max_per_customer' => 1]);
        $this->assertSame(1.0, $this->quote([$once], $line)->discount);
        $this->assertSame(0.0, $this->quote([$once], $line, [], [$once->id => 1])->discount);
    }

    public function testASegmentPromotionNeedsACustomerInThatSegment()
    {
        $regulars = $this->promo(['value' => 10, 'audience' => 'regular']);
        $line = [$this->line('a', 1, 10)];

        $this->assertSame(0.0, $this->quote([$regulars], $line)->discount, 'a guest');
        $this->assertSame(0.0, $this->quote([$regulars], $line, ['new'])->discount);
        $this->assertSame(1.0, $this->quote([$regulars], $line, ['new', 'regular'])->discount);
    }

    public function testOnlyActivePromotionsInsideTheirCalendarAtTheDepartureApply()
    {
        $line = [$this->line('a', 1, 10)];
        $this->assertSame(0.0, $this->quote([$this->promo(['value' => 10, 'status' => Promotion::PAUSED])], $line)->discount);
        $this->assertSame(0.0, $this->quote([$this->promo(['value' => 10, 'status' => Promotion::DRAFT])], $line)->discount);

        // 12:00 UTC = 13:00 in Zurich in December: a 18:00-20:00 slot does not hold, a 12:30-14:00 one does
        $this->assertSame(0.0, $this->quote([$this->promo(['value' => 10, 'time_from' => '18:00:00', 'time_to' => '20:00:00'])], $line)->discount);
        $this->assertSame(1.0, $this->quote([$this->promo(['value' => 10, 'time_from' => '12:30:00', 'time_to' => '14:00:00'])], $line)->discount);
    }

    public function testThePromotionIsEvaluatedOnTheDepartureNotOnTheTimeOfPayment()
    {
        // pays at 17:00 (now), leaves at 18:30: the happy hour 18:00-20:00 applies
        $happyHour = $this->promo(['value' => 10, 'time_from' => '18:00:00', 'time_to' => '20:00:00']);
        $engine = new PromotionEngine;
        $lines = [$this->line('a', 1, 10)];

        $q = $engine->quote([$happyHour], $lines, CarbonImmutable::parse('2026-12-18 17:30:00', 'UTC'), [], [], CarbonImmutable::parse('2026-12-18 16:00:00', 'UTC'));
        $this->assertSame(1.0, $q->discount);
        $this->assertSame('2026-12-18T17:30:00Z', $q->toArray()['served_at']);
    }

    public function testAPromotionThatEndsBeforeALaterDepartureExplainsWhy()
    {
        $endsToday = $this->promo(['value' => 10, 'ends_at' => '2026-12-18 20:00:00']);
        $engine = new PromotionEngine;
        $lines = [$this->line('a', 1, 10)];

        $q = $engine->quote([$endsToday], $lines, CarbonImmutable::parse('2026-12-19 09:00:00', 'UTC'), [], [], CarbonImmutable::parse('2026-12-18 12:00:00', 'UTC'));

        $this->assertSame(0.0, $q->discount);
        $this->assertSame('ends_before_departure', $q->hints[0]['code']);
    }

    public function testTheSameInputGivesTheSameQuoteAndAnAmountWithNoCentsLost()
    {
        $promos = [$this->promo(['value' => 12.5], [['course' => 'pizza']]), $this->promo(['kind' => Promotion::AMOUNT_OFF, 'scope' => Promotion::SCOPE_ORDER, 'value' => 3.33])];
        $lines = [$this->line('a', 1, 13.37, 3), $this->line('b', 2, 6.66, 2, 'dessert')];

        $first = $this->quote($promos, $lines)->toArray();
        $this->assertSame($first, $this->quote(array_reverse($promos), $lines)->toArray());
        $this->assertSame(round($first['subtotal'] - $first['discount'], 2), $first['total']);
        $this->assertEqualsWithDelta(array_sum(array_column($first['lines'], 'total')) - array_sum(array_column($first['applied'], 'amount')) + array_sum(array_column($first['lines'], 'discount')), $first['total'], 0.001);
    }
}
