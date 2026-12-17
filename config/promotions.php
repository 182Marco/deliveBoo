<?php

// Promotions (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §2-§4). Defaults only: a promotion can override the
// thresholds of its customer segment in promotions.audience_params.
return [
    // allowed range of the value of a promotion: percent 1-90 (%), euros for amount_off and special_price
    'percent' => ['min' => 1, 'max' => 90],

    // customer segments (§4.2), always per restaurant and only for logged-in customers; a segment is a filter, not a partition.
    // days are counted back from now: no fixed date in the code (the demo data keep moving with the real time)
    'segments' => [
        // no paid order at this restaurant
        'new' => [],
        // at least `orders` orders in total and the last one within `last_days`
        'regular' => ['orders' => 4, 'last_days' => 90],
        // at least `orders` orders in the last `days` days
        'frequent' => ['orders' => 3, 'days' => 90],
        // `min`-`max` orders in the last `days` days and the last one within `last_days`
        'occasional' => ['min' => 1, 'max' => 2, 'days' => 180, 'last_days' => 60],
        // at least `orders` orders, the last one between `from_days` and `to_days` ago
        'lapsed' => ['orders' => 2, 'from_days' => 60, 'to_days' => 365],
        // spending of the last `days` days in the top / bottom share of the customers of the restaurant
        'top_spenders' => ['days' => 180, 'share' => 0.20],
        'low_spenders' => ['days' => 180, 'share' => 0.50],
    ],

    // how far ahead an order can be scheduled, hence how far a promotion is evaluated on the departure time (§2.2)
    'horizon_days' => 7,

    // promotions a restaurant can have switched on at the same time
    'max_live_per_restaurant' => 20,

    // offers on the home page (GET /api/deals): at most one per restaurant
    'deals_limit' => 10,
];
