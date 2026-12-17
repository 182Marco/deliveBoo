<?php

namespace App\Promotions;

use Carbon\CarbonImmutable;

/**
 * The result of PromotionEngine::quote (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §2): what the bag costs at a
 * given departure time. Amounts are floats with two decimals, computed from whole cents. A line total is always
 * (unit_price - unit_discount) x quantity; the discount of an order promotion is not split over the lines.
 *
 * lines:   [{line, plate_id, quantity, unit_price, unit_discount, discount, total, promotion_id}]
 * applied: [{id, label, amount, eligible}] one per promotion that gave a discount; eligible = the value it acted on
 * hints:   [{id, code, params}] why a promotion did not apply (min_subtotal, min_items, ends_before_departure)
 */
final class Quote
{
    public function __construct(
        public readonly CarbonImmutable $servedAt,
        public readonly array $lines,
        public readonly float $subtotal,
        public readonly float $discount,
        public readonly float $total,
        public readonly array $applied,
        public readonly array $hints,
    ) {}

    public function toArray(): array
    {
        return [
            'served_at' => $this->servedAt->utc()->toIso8601ZuluString(),
            'lines' => $this->lines,
            'subtotal' => $this->subtotal,
            'discount' => $this->discount,
            'total' => $this->total,
            'applied' => $this->applied,
            'hints' => $this->hints,
        ];
    }
}
