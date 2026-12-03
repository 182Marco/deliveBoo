<?php

namespace App\Promotions;

use Carbon\CarbonImmutable;

/**
 * The price of a bag at one moment (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §2), as PromotionEngine computed
 * it. Amounts are integer cents inside, floats with 2 decimals only in toArray(). For every line:
 * unit_price (list price, extras included) − unit_discount = net unit price; net unit × quantity = line total, always.
 */
final class Quote
{
    /**
     * @param  list<array{line: string, quantity: int, unit_price: int, unit_discount: int, discount: int, promotion_id: ?int}>  $lines
     * @param  list<array{id: int, label: string, amount: int, eligible: int}>  $applied  eligible = the value it acted on
     * @param  list<array{id: int, code: string, params: array}>  $hints
     */
    public function __construct(
        public readonly CarbonImmutable $servedAt,
        public readonly array $lines,
        public readonly int $subtotal,
        public readonly int $lineDiscount,
        public readonly int $orderDiscount,
        public readonly ?int $orderPromotionId,
        public readonly array $applied,
        public readonly array $hints,
    ) {}

    public function discount(): int
    {
        return $this->lineDiscount + $this->orderDiscount;
    }

    public function total(): int
    {
        return $this->subtotal - $this->discount();
    }

    /** the line of the quote by its key */
    public function line(string $key): ?array
    {
        foreach ($this->lines as $line) {
            if ($line['line'] === $key) {
                return $line;
            }
        }

        return null;
    }

    public function toArray(): array
    {
        $euro = fn (int $cents) => round($cents / 100, 2);

        return [
            'served_at' => $this->servedAt->utc()->toIso8601ZuluString(),
            'lines' => array_map(fn (array $l) => [
                'line' => $l['line'],
                'quantity' => $l['quantity'],
                'unit_price' => $euro($l['unit_price']),
                'unit_discount' => $euro($l['unit_discount']),
                'discount' => $euro($l['discount']),
                'total' => $euro(($l['unit_price'] - $l['unit_discount']) * $l['quantity']),
                'promotion_id' => $l['promotion_id'],
            ], $this->lines),
            'subtotal' => $euro($this->subtotal),
            'discount' => $euro($this->discount()),
            'total' => $euro($this->total()),
            'applied' => array_map(fn (array $a) => ['id' => $a['id'], 'label' => $a['label'], 'amount' => $euro($a['amount'])], $this->applied),
            'hints' => $this->hints,
        ];
    }
}
