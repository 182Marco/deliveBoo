<?php

namespace App\Promotions;

/**
 * Who the quote is for, as the promotion engine needs it: the segments the customer belongs to at this restaurant
 * with the default rules (App\Promotions\Audience::customer; null = a guest, a restaurateur or an admin: only "all"
 * promotions), how many paid redemptions of each promotion they already have (max_per_customer) and, for a promotion
 * that overrides the rules of its segment (audience_params), the check with those rules.
 */
final class Customer
{
    /**
     * @param  list<string>|null  $segments
     * @param  array<int, int>  $used  promotion id => paid redemptions of this customer
     */
    public function __construct(
        public readonly ?array $segments = null,
        public readonly array $used = [],
        private readonly ?\Closure $withParams = null,
    ) {}

    /** the same customer with the uses read again (at payment, under the lock of the promotions) */
    public function withUsed(array $used): self
    {
        return new self($this->segments, $used, $this->withParams);
    }

    public static function guest(): self
    {
        return new self;
    }

    public function isGuest(): bool
    {
        return $this->segments === null;
    }

    /** in the audience of a promotion; $params = its audience_params (null or empty = the defaults) */
    public function belongsTo(string $audience, ?array $params = null): bool
    {
        if ($audience === \App\Promotion::ALL) {
            return true;
        }
        if ($this->segments === null) {
            return false;
        }

        return $params && $this->withParams ? ($this->withParams)($audience, $params) : in_array($audience, $this->segments, true);
    }
}
