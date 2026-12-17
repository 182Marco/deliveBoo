<?php

namespace App\Promotions;

use RuntimeException;

// the price of a bag changed between the quote and the moment the promotions were locked for the order
final class TotalChanged extends RuntimeException
{
    public function __construct(public readonly Quote $quote)
    {
        parent::__construct('The total of the order changed.');
    }
}
