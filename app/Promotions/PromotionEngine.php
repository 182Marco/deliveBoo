<?php

namespace App\Promotions;

use App\Plate;
use App\Promotion;
use App\Restaurant;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The one promotion engine (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §2): pure and deterministic, called with
 * the same input by the menu, the home deals, the bag, the order and the demo campaigns. The front end never computes
 * a discount. Rules (§2.3), all amounts in integer cents:
 *   1. a promotion counts when it is active, its calendar contains served_at (PromotionSchedule), it has redemptions,
 *      budget and uses per customer left, and the customer is in its audience (guests: "all" only);
 *   2. the base of a dish discount is the price of the dish without extras (extras stay at full price);
 *   3. one promotion per line at most, the largest unit discount (tie: lowest id); unit discount = half-up percent of
 *      the base, or base − special price (never below 0); line discount = unit discount × quantity;
 *   4. at most one order promotion, on the eligible subtotal after the line discounts; amount_off never above it;
 *   5. order and line discounts add up only when every promotion involved is stackable, otherwise the engine compares
 *      "lines only" with "order + stackable lines" and keeps the larger discount (tie: lines only);
 *   6. min_subtotal (gross subtotal) and min_items (eligible portions) not met → not applied, with a hint;
 *   7. a promotion whose discount would exceed its remaining budget is not applied (never a half discount).
 * Hints explain what is close: min_subtotal / min_items (what is missing), login (a segment promotion for a guest),
 * expires_before_departure (live now, ended when the order leaves).
 */
final class PromotionEngine
{
    /**
     * A line of the bag or of the order for quote().
     *
     * @return array{line: string, plate: Plate, quantity: int, unit_price: float}
     */
    public static function line(string $key, Plate $plate, int $quantity, float $unitPrice): array
    {
        return ['line' => $key, 'plate' => $plate, 'quantity' => $quantity, 'unit_price' => $unitPrice];
    }

    /**
     * @param  list<array{line: string, plate: Plate, quantity: int, unit_price: float}>  $lines
     * @param  Collection<int, Promotion>|null  $promotions  default: the active promotions of the restaurant with their targets
     */
    public static function quote(Restaurant $restaurant, array $lines, CarbonInterface $servedAt, Customer $customer,
        ?CarbonInterface $now = null, ?Collection $promotions = null): Quote
    {
        $servedAt = CarbonImmutable::instance($servedAt)->utc();
        $now = CarbonImmutable::instance($now ?? CarbonImmutable::now())->utc();
        $promotions ??= Promotion::where('restaurant_id', $restaurant->id)->where('status', Promotion::ACTIVE)
            ->with('targets')->orderBy('id')->get();

        $rows = [];
        foreach ($lines as $line) {
            $unit = self::cents($line['unit_price']);
            $rows[] = [
                'line' => $line['line'], 'plate_id' => $line['plate']->id, 'course' => $line['plate']->course,
                'restaurant_id' => $line['plate']->restaurant_id, 'quantity' => (int) $line['quantity'],
                'unit' => $unit, 'base' => min($unit, self::cents((float) $line['plate']->price)),
            ];
        }
        $subtotal = array_sum(array_map(fn ($r) => $r['unit'] * $r['quantity'], $rows));

        $items = [];
        $orders = [];
        $hints = [];
        foreach ($promotions->sortBy('id') as $promotion) {
            $candidate = self::candidate($promotion, $restaurant, $rows, $subtotal, $servedAt, $now, $customer, $hints);
            if ($candidate !== null) {
                $candidate['scope'] === Promotion::ORDER ? $orders[] = $candidate : $items[] = $candidate;
            }
        }

        // A: line discounts only
        $best = ['lines' => self::assign($rows, $items), 'order' => null];
        $bestTotal = array_sum($best['lines']['totals']);
        // B: one order promotion + the stackable line promotions when it is stackable too
        foreach ($orders as $order) {
            $set = $order['promotion']->stackable ? array_values(array_filter($items, fn ($c) => $c['promotion']->stackable)) : [];
            $assigned = self::assign($rows, $set);
            $base = 0;
            foreach ($rows as $i => $row) {
                if (isset($order['eligible'][$i])) {
                    $base += ($row['unit'] - $assigned['unit'][$i]) * $row['quantity'];
                }
            }
            $amount = self::orderDiscount($order['promotion'], $base);
            if ($amount <= 0 || $amount > $order['budget']) {
                continue;
            }
            $total = array_sum($assigned['totals']) + $amount;
            if ($total > $bestTotal) {
                $best = ['lines' => $assigned, 'order' => ['promotion' => $order['promotion'], 'amount' => $amount, 'base' => $base]];
                $bestTotal = $total;
            }
        }

        return self::build($servedAt, $rows, $subtotal, $best, $hints, $promotions->pluck('name', 'id')->all());
    }

    /**
     * The menu price of dishes (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §7.2): for every plate the best line
     * promotion of one plain portion at served_at for this customer, with the same rules as quote() but without the
     * conditions on the bag (min_subtotal, min_items: "conditional" says the price needs them). Order promotions never
     * change a dish price. null = no promotion for that dish.
     *
     * @param  iterable<Plate>  $plates
     * @return array<int, array{promotion_id: int, unit_discount: int, price: int, conditional: bool}|null>  cents
     */
    public static function platePrices(Restaurant $restaurant, iterable $plates, CarbonInterface $servedAt, Customer $customer,
        ?CarbonInterface $now = null, ?Collection $promotions = null): array
    {
        $servedAt = CarbonImmutable::instance($servedAt)->utc();
        $now = CarbonImmutable::instance($now ?? CarbonImmutable::now())->utc();
        $promotions ??= Promotion::where('restaurant_id', $restaurant->id)->where('status', Promotion::ACTIVE)
            ->with('targets')->orderBy('id')->get();
        $items = $promotions->where('scope', Promotion::ITEMS)->sortBy('id');

        $prices = [];
        foreach ($plates as $plate) {
            $base = self::cents((float) $plate->price);
            // as if the bag met every condition: they are shown next to the price, not checked here
            $row = ['line' => (string) $plate->id, 'plate_id' => $plate->id, 'course' => $plate->course,
                'restaurant_id' => $plate->restaurant_id, 'quantity' => 255, 'unit' => $base, 'base' => $base];
            $best = null;
            foreach ($items as $promotion) {
                $hints = [];
                $candidate = self::candidate($promotion, $restaurant, [$row], PHP_INT_MAX >> 1, $servedAt, $now, $customer, $hints);
                $discount = $candidate === null ? 0 : self::unitDiscount($promotion, $base);
                if ($discount > 0 && $discount <= $candidate['budget'] && ($best === null || $discount > $best['unit_discount'])) {
                    $best = ['promotion_id' => $promotion->id, 'unit_discount' => $discount, 'price' => $base - $discount,
                        'conditional' => $promotion->min_subtotal !== null || $promotion->min_items !== null];
                }
            }
            $prices[$plate->id] = $best;
        }

        return $prices;
    }

    /** the promotion as a candidate for this bag, or null (with a hint when something is close) */
    private static function candidate(Promotion $promotion, Restaurant $restaurant, array $rows, int $subtotal,
        CarbonImmutable $servedAt, CarbonImmutable $now, Customer $customer, array &$hints): ?array
    {
        $kindFits = match ($promotion->kind) {
            Promotion::PERCENT => in_array($promotion->scope, Promotion::SCOPES, true),
            Promotion::SPECIAL_PRICE => $promotion->scope === Promotion::ITEMS,
            Promotion::AMOUNT_OFF => $promotion->scope === Promotion::ORDER,
            default => false,
        };
        if (! $kindFits || $promotion->restaurant_id !== $restaurant->id || $promotion->status !== Promotion::ACTIVE
            || $promotion->trashed() || $promotion->isExhausted()) {
            return null;
        }
        if (! PromotionSchedule::matches($promotion, $servedAt)) {
            // live for the customer now, over when the order leaves (§2.2 rule 4)
            if ($promotion->ends_at !== null && $promotion->ends_at <= $servedAt && PromotionSchedule::matches($promotion, $now)) {
                $hints[] = ['id' => $promotion->id, 'code' => 'expires_before_departure', 'params' => ['ends_at' => $promotion->ends_at->utc()->toIso8601ZuluString()]];
            }

            return null;
        }
        if ($promotion->max_per_customer !== null && ($customer->used[$promotion->id] ?? 0) >= $promotion->max_per_customer) {
            return null;
        }
        if (! $customer->belongsTo($promotion->audience ?? Promotion::ALL, $promotion->audience_params)) {
            if ($customer->isGuest()) {
                $hints[] = ['id' => $promotion->id, 'code' => 'login', 'params' => []];
            }

            return null;
        }

        $eligible = self::eligibleLines($promotion, $restaurant, $rows);
        if ($eligible === []) {
            return null;
        }
        if ($promotion->min_subtotal !== null && $subtotal < self::cents($promotion->min_subtotal)) {
            $hints[] = ['id' => $promotion->id, 'code' => 'min_subtotal', 'params' => ['missing' => round((self::cents($promotion->min_subtotal) - $subtotal) / 100, 2)]];

            return null;
        }
        $portions = array_sum(array_map(fn ($i) => $rows[$i]['quantity'], array_keys($eligible)));
        if ($promotion->min_items !== null && $portions < $promotion->min_items) {
            $hints[] = ['id' => $promotion->id, 'code' => 'min_items', 'params' => ['missing' => $promotion->min_items - $portions]];

            return null;
        }

        return [
            'promotion' => $promotion, 'scope' => $promotion->scope, 'eligible' => $eligible,
            // remaining budget in cents, PHP_INT_MAX without a budget
            'budget' => $promotion->budget === null ? PHP_INT_MAX : max(0, self::cents($promotion->budget) - self::cents($promotion->discount_total)),
        ];
    }

    /**
     * indexes of the lines a promotion applies to: the included dishes or courses (none = the whole menu) minus the
     * excluded ones; dishes of another restaurant never (a target of another restaurant is ignored)
     *
     * @return array<int, true>
     */
    private static function eligibleLines(Promotion $promotion, Restaurant $restaurant, array $rows): array
    {
        $plates = ['in' => [], 'out' => []];
        $courses = ['in' => [], 'out' => []];
        $included = false;
        foreach ($promotion->targets as $target) {
            $side = $target->excluded ? 'out' : 'in';
            $included = $included || ! $target->excluded;
            if ($target->plate_id !== null) {
                $plates[$side][(int) $target->plate_id] = true;
            } elseif ($target->course !== null) {
                $courses[$side][$target->course] = true;
            }
        }
        $eligible = [];
        foreach ($rows as $i => $row) {
            if ($row['restaurant_id'] !== $restaurant->id || isset($plates['out'][$row['plate_id']]) || isset($courses['out'][$row['course']])) {
                continue;
            }
            if (! $included || isset($plates['in'][$row['plate_id']]) || isset($courses['in'][$row['course']])) {
                $eligible[$i] = true;
            }
        }

        return $eligible;
    }

    /**
     * the best line promotion of every line; a promotion whose total exceeds its remaining budget is dropped and the
     * lines are assigned again without it
     *
     * @return array{unit: array<int, int>, promotion: array<int, ?int>, totals: array<int, int>}
     */
    private static function assign(array $rows, array $candidates): array
    {
        while (true) {
            $unit = array_fill_keys(array_keys($rows), 0);
            $owner = array_fill_keys(array_keys($rows), null);
            foreach ($rows as $i => $row) {
                foreach ($candidates as $c) {
                    if (! isset($c['eligible'][$i])) {
                        continue;
                    }
                    $discount = self::unitDiscount($c['promotion'], $row['base']);
                    // candidates come sorted by id: a tie keeps the lowest id
                    if ($discount > $unit[$i]) {
                        $unit[$i] = $discount;
                        $owner[$i] = $c['promotion']->id;
                    }
                }
            }
            $totals = [];
            foreach ($rows as $i => $row) {
                if ($owner[$i] !== null) {
                    $totals[$owner[$i]] = ($totals[$owner[$i]] ?? 0) + $unit[$i] * $row['quantity'];
                }
            }
            $over = array_map(fn ($c) => $c['promotion']->id,
                array_filter($candidates, fn ($c) => ($totals[$c['promotion']->id] ?? 0) > $c['budget']));
            if ($over === []) {
                return ['unit' => $unit, 'promotion' => $owner, 'totals' => $totals];
            }
            $candidates = array_values(array_filter($candidates, fn ($c) => ! in_array($c['promotion']->id, $over, true)));
        }
    }

    /** unit discount of a line promotion on a dish base price, never above the base */
    private static function unitDiscount(Promotion $promotion, int $base): int
    {
        $discount = match ($promotion->kind) {
            Promotion::PERCENT => self::percentOf($base, $promotion->value),
            Promotion::SPECIAL_PRICE => $base - self::cents($promotion->value),
            default => 0,
        };

        return max(0, min($base, $discount));
    }

    private static function orderDiscount(Promotion $promotion, int $base): int
    {
        return match ($promotion->kind) {
            Promotion::PERCENT => min($base, self::percentOf($base, $promotion->value)),
            Promotion::AMOUNT_OFF => min($base, self::cents($promotion->value)),
            default => 0,
        };
    }

    /** $percent of $cents rounded half up, in integers (percent with up to 2 decimals) */
    private static function percentOf(int $cents, float $percent): int
    {
        return intdiv($cents * (int) round($percent * 100) + 5000, 10000);
    }

    private static function cents(float $euro): int
    {
        return (int) round($euro * 100);
    }

    /** @param array<int, string> $names promotion id => name (the label of an applied promotion) */
    private static function build(CarbonImmutable $servedAt, array $rows, int $subtotal, array $best, array $hints, array $names): Quote
    {
        $lines = [];
        foreach ($rows as $i => $row) {
            $lines[] = [
                'line' => $row['line'], 'quantity' => $row['quantity'], 'unit_price' => $row['unit'],
                'unit_discount' => $best['lines']['unit'][$i], 'discount' => $best['lines']['unit'][$i] * $row['quantity'],
                'promotion_id' => $best['lines']['promotion'][$i],
            ];
        }
        // eligible = what the promotion acted on: the list value of its lines, or the order base after line discounts
        $eligible = [];
        foreach ($rows as $i => $row) {
            if (($owner = $best['lines']['promotion'][$i]) !== null) {
                $eligible[$owner] = ($eligible[$owner] ?? 0) + $row['unit'] * $row['quantity'];
            }
        }
        $applied = [];
        foreach ($best['lines']['totals'] as $id => $amount) {
            $applied[$id] = ['id' => $id, 'label' => (string) ($names[$id] ?? ''), 'amount' => $amount, 'eligible' => $eligible[$id] ?? 0];
        }
        $order = $best['order'];
        if ($order !== null) {
            $id = $order['promotion']->id;
            $applied[$id] = ['id' => $id, 'label' => $order['promotion']->name,
                'amount' => ($applied[$id]['amount'] ?? 0) + $order['amount'], 'eligible' => ($applied[$id]['eligible'] ?? 0) + $order['base']];
        }
        ksort($applied);
        $used = array_keys($applied);

        return new Quote(
            $servedAt, $lines, $subtotal, array_sum($best['lines']['totals']), $order['amount'] ?? 0,
            $order['promotion']->id ?? null, array_values($applied),
            array_values(array_filter($hints, fn ($h) => ! in_array($h['id'], $used, true))),
        );
    }
}
