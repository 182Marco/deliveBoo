<?php

namespace App\Promotions;

/**
 * Who the quote is for, as the promotion engine needs it: the segments the customer belongs to at this restaurant
 * (App\Promotions\Audience, step 12; null = a guest, a restaurateur or an admin: only "all" promotions) and how many
 * paid redemptions of each promotion they already have (max_per_customer).
 */
final class Customer
{
    /**
     * @param  list<string>|null  $segments
     * @param  array<int, int>  $used  promotion id => paid redemptions of this customer
     */
    public function __construct(public readonly ?array $segments = null, public readonly array $used = []) {}

    public static function guest(): self
    {
        return new self;
    }

    public function isGuest(): bool
    {
        return $this->segments === null;
    }

    public function belongsTo(string $audience): bool
    {
        return $audience === \App\Promotion::ALL || in_array($audience, $this->segments ?? [], true);
    }
}
