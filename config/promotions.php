<?php

// Promotions of the restaurants (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §2–§4). Thresholds measured on the
// demo data so that every segment is populated in every demo place (§4.2); a promotion may override them in
// audience_params. Windows always start from now: the demo-data system keeps the history in the present.
return [
    // customer segments (App\Promotions\Audience), per restaurant, on paid orders not cancelled
    'segments' => [
        // 0 paid orders at this place
        'new' => [],
        // at least min_orders in total and the last one within last_within_days
        'regular' => ['min_orders' => 4, 'last_within_days' => 90],
        // at least min_orders in the last window_days
        'frequent' => ['min_orders' => 3, 'window_days' => 90],
        // between min_orders and max_orders in the last window_days, the last one within last_within_days
        'occasional' => ['min_orders' => 1, 'max_orders' => 2, 'window_days' => 180, 'last_within_days' => 60],
        // at least min_orders, the last one between after_days and before_days ago
        'lapsed' => ['min_orders' => 2, 'after_days' => 60, 'before_days' => 365],
        // spending of the last window_days in the top / bottom share of the customers of the place
        'top_spenders' => ['share' => 20, 'window_days' => 180],
        'low_spenders' => ['share' => 50, 'window_days' => 180],
    ],

    // promotions live at the same time in one restaurant
    'max_live_per_restaurant' => 20,

    // highest percentage of a "percent" promotion
    'max_percent' => 90,

    // minutes a pending redemption (order created, payment running) holds its use and its budget; after that an
    // interrupted payment no longer blocks the limits (App\Promotions\Redemptions)
    'pending_hold_minutes' => 15,

    // offers in the home section «Deals» (GET /api/deals)
    // an amount off without a minimum order is ranked as a percentage of this subtotal (App\Promotions\Deals)
    'deals_reference_subtotal' => 30,
    'deals_limit' => 10,
];
