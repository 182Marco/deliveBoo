<?php

namespace App\Promotions;

use App\Promotion;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The one place that computes a discount (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §2.3). Pure and deterministic:
 * it reads no database and no clock, so the menu, the home, the bag and the order all get the same answer from the same
 * input. Everything is computed in whole cents.
 *
 * - a promotion is eligible when it is active, inside its calendar at the departure time (PromotionSchedule), with room
 *   in its limits and budget, and the customer is in its segment;
 * - dish promotions (percent on items, special price): per line the single best one (the highest discount, then the
 *   lowest id), on the price of the dish without extras;
 * - order promotions (amount off, percent on the order): at most one, on the subtotal after the line discounts;
 * - line and order promotions add up only when all of them are stackable, otherwise the better alternative wins;
 * - a promotion that would exceed what is left of its budget is not applied (no half discounts);
 * - a minimum not reached gives a hint with what is missing.
 */
final class PromotionEngine
{
    /**
     * @param  iterable<Promotion>  $promotions  of ONE restaurant, with their targets loaded
     * @param  array<int, array{line: string, plate_id: int, course: ?string, base: float, extras: float, quantity: int}>  $lines
     *         base = price of the dish, extras = surcharge of the extras of one portion
     * @param  array<int, string>|\Closure(Promotion): bool  $segments  the segments the customer belongs to ('all' is always implied),
     *         or the qualifier of App\Promotions\Audience, which also honours the thresholds of each promotion
     * @param  array<int, int>  $usedByCustomer  promotion id => paid redemptions of this customer
     * @param  CarbonInterface|null  $now  only to explain a promotion that ends before a later departure
     */
    public function quote(iterable $promotions, array $lines, CarbonInterface $servedAt, array|\Closure $segments = [], array $usedByCustomer = [], ?CarbonInterface $now = null): Quote
    {
        $servedAt = CarbonImmutable::instance($servedAt);
        $inSegment = $segments instanceof \Closure ? $segments : fn (Promotion $p) => in_array($p->audience, [...$segments, Promotion::ALL], true);
        $hints = [];

        $rows = [];
        foreach (array_values($lines) as $i => $l) {
            $rows[$i] = [
                'line' => $l['line'], 'plate_id' => (int) $l['plate_id'], 'course' => $l['course'] ?? null,
                'base' => self::cents($l['base']), 'extras' => self::cents($l['extras'] ?? 0), 'qty' => (int) $l['quantity'],
            ];
        }
        $gross = array_sum(array_map(fn ($r) => ($r['base'] + $r['extras']) * $r['qty'], $rows));
        $portions = array_sum(array_column($rows, 'qty'));

        $itemPromos = [];
        $orderPromos = [];
        foreach ($promotions as $p) {
            if ($p->status !== Promotion::ACTIVE || ! $this->hasRoom($p, $usedByCustomer) || ! $inSegment($p)) {
                continue;
            }
            if (! PromotionSchedule::isWithin($p, $servedAt)) {
                if ($now && $p->ends_at && $p->ends_at <= $servedAt && PromotionSchedule::isWithin($p, $now)) {
                    $hints[] = ['id' => $p->id, 'code' => 'ends_before_departure', 'params' => ['ends_at' => $p->ends_at->utc()->toIso8601ZuluString()]];
                }

                continue;
            }
            if ($this->isOrderPromotion($p)) {
                $miss = self::missing($p, $gross, $portions);
                $miss ? $hints[] = ['id' => $p->id, ...$miss] : $orderPromos[] = $p;
            } else {
                $matched = array_filter(array_keys($rows), fn ($i) => $this->matches($p, $rows[$i]));
                $miss = self::missing($p, $gross, array_sum(array_map(fn ($i) => $rows[$i]['qty'], $matched)));
                if ($miss) {
                    $hints[] = ['id' => $p->id, ...$miss];
                } elseif ($matched) {
                    $itemPromos[] = $p;
                }
            }
        }

        // the best of: only line promotions, or one order promotion (with the stackable line promotions when it is stackable)
        $best = ['rows' => $this->rowDiscounts($itemPromos, $rows), 'order' => null];
        $best['total'] = self::sum($best['rows']);
        foreach ($orderPromos as $o) {
            $rowsB = $o->stackable ? $this->rowDiscounts(array_values(array_filter($itemPromos, fn ($p) => $p->stackable)), $rows) : [];
            $base = $gross - self::sum($rowsB);
            $amount = $this->orderDiscount($o, $base);
            if ($amount <= 0 || $amount > $this->residual($o)) {
                continue;
            }
            $total = self::sum($rowsB) + $amount;
            if ($total > $best['total'] || ($total === $best['total'] && $best['order'] && $o->id < $best['order'][0]->id)) {
                $best = ['rows' => $rowsB, 'order' => [$o, $amount], 'total' => $total];
            }
        }

        return $this->build($servedAt, $rows, $gross, $best, $hints);
    }

    // line index => [promotion, unit discount in cents, quantity] for the best promotion of every line, within the budgets
    private function rowDiscounts(array $promotions, array $rows): array
    {
        $assigned = [];
        while (true) {
            $assigned = [];
            foreach ($rows as $i => $r) {
                $pick = null;
                foreach ($promotions as $p) {
                    $unit = $this->matches($p, $r) ? $this->unitDiscount($p, $r['base']) : 0;
                    if ($unit > 0 && ($pick === null || $unit > $pick[1] || ($unit === $pick[1] && $p->id < $pick[0]->id))) {
                        $pick = [$p, $unit];
                    }
                }
                if ($pick) {
                    $assigned[$i] = [...$pick, $r['qty']];
                }
            }
            // a promotion over its budget leaves, the others are recomputed
            $over = null;
            foreach ($promotions as $p) {
                $spent = array_sum(array_map(fn ($i, $a) => $a[0]->id === $p->id ? $a[1] * $rows[$i]['qty'] : 0, array_keys($assigned), $assigned));
                if ($spent > $this->residual($p)) {
                    $over = $p;
                    break;
                }
            }
            if (! $over) {
                return $assigned;
            }
            $promotions = array_values(array_filter($promotions, fn ($p) => $p->id !== $over->id));
        }
    }

    private function build(CarbonImmutable $servedAt, array $rows, int $gross, array $best, array $hints): Quote
    {
        $lines = [];
        $byPromotion = [];
        $eligible = [];
        $names = [];
        foreach ($rows as $i => $r) {
            [$p, $unit] = $best['rows'][$i] ?? [null, 0];
            $listUnit = $r['base'] + $r['extras'];
            $lines[] = [
                'line' => $r['line'], 'plate_id' => $r['plate_id'], 'quantity' => $r['qty'],
                'unit_price' => self::money($listUnit), 'unit_discount' => self::money($unit),
                'discount' => self::money($unit * $r['qty']), 'total' => self::money(($listUnit - $unit) * $r['qty']),
                'promotion_id' => $p?->id,
            ];
            if ($p) {
                $byPromotion[$p->id] = ($byPromotion[$p->id] ?? 0) + $unit * $r['qty'];
                $eligible[$p->id] = ($eligible[$p->id] ?? 0) + $r['base'] * $r['qty'];
                $names[$p->id] = $p->name;
            }
        }
        if ($best['order']) {
            [$o, $amount] = $best['order'];
            $byPromotion[$o->id] = ($byPromotion[$o->id] ?? 0) + $amount;
            // an order promotion acts on what is left after the line discounts
            $eligible[$o->id] = $gross - self::sum($best['rows']);
            $names[$o->id] = $o->name;
        }
        $applied = [];
        foreach ($byPromotion as $id => $cents) {
            $applied[] = ['id' => $id, 'label' => $names[$id], 'amount' => self::money($cents), 'eligible' => self::money($eligible[$id])];
        }
        $discount = $best['total'];

        return new Quote($servedAt, $lines, self::money($gross), self::money($discount), self::money($gross - $discount), $applied, $hints);
    }

    // order promotions act on the total; amount_off always does, a percent promotion when its scope is the order
    private function isOrderPromotion(Promotion $p): bool
    {
        return $p->kind === Promotion::AMOUNT_OFF || ($p->kind === Promotion::PERCENT && $p->scope === Promotion::SCOPE_ORDER);
    }

    private function orderDiscount(Promotion $p, int $base): int
    {
        $value = self::cents($p->value);

        return max(0, $p->kind === Promotion::AMOUNT_OFF ? min($value, $base) : self::percentOf($base, $p->value));
    }

    // discount of ONE portion of a dish, on its price without extras
    private function unitDiscount(Promotion $p, int $base): int
    {
        return $p->kind === Promotion::SPECIAL_PRICE ? max(0, $base - self::cents($p->value)) : self::percentOf($base, $p->value);
    }

    // a line is hit when the dish is not excluded and (nothing is included, or the dish or its course is)
    private function matches(Promotion $p, array $line): bool
    {
        $included = false;
        $hit = false;
        foreach ($p->targets as $t) {
            $isThis = $t->plate_id ? (int) $t->plate_id === $line['plate_id'] : ($t->course !== null && $t->course === $line['course']);
            if ($t->excluded && $isThis) {
                return false;
            }
            if (! $t->excluded) {
                $included = true;
                $hit = $hit || $isThis;
            }
        }

        return ! $included || $hit;
    }

    private function hasRoom(Promotion $p, array $usedByCustomer): bool
    {
        return ($p->max_redemptions === null || $p->redemptions_count < $p->max_redemptions)
            && $this->residual($p) > 0
            && ($p->max_per_customer === null || ($usedByCustomer[$p->id] ?? 0) < $p->max_per_customer);
    }

    // what is left of the budget in cents (PHP_INT_MAX = no budget)
    private function residual(Promotion $p): int
    {
        return $p->budget === null ? PHP_INT_MAX : max(0, self::cents($p->budget) - self::cents($p->discount_total));
    }

    // the minimums not reached, as a hint with what is missing
    private static function missing(Promotion $p, int $gross, int $portions): ?array
    {
        if ($p->min_subtotal !== null && $gross < self::cents($p->min_subtotal)) {
            return ['code' => 'min_subtotal', 'params' => ['missing' => self::money(self::cents($p->min_subtotal) - $gross)]];
        }
        if ($p->min_items !== null && $portions < $p->min_items) {
            return ['code' => 'min_items', 'params' => ['missing' => $p->min_items - $portions]];
        }

        return null;
    }

    // total of the line discounts in cents: [promotion, unit discount, quantity] per line
    private static function sum(array $assigned): int
    {
        return array_sum(array_map(fn ($a) => $a[1] * $a[2], $assigned));
    }

    private static function cents(float|int|string|null $euros): int
    {
        return (int) round(((float) $euros) * 100);
    }

    private static function money(int $cents): float
    {
        return round($cents / 100, 2);
    }

    // half up on whole cents: percent has at most two decimals (12.5 % = 1250 basis points)
    private static function percentOf(int $cents, float $percent): int
    {
        return intdiv(2 * $cents * (int) round($percent * 100) + 10000, 20000);
    }
}
