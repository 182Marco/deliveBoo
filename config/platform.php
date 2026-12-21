<?php

// Platform backoffice (/platform) settings. See .claude/plans/PIANO_AUTH_CLIENTI.md, decision D5.
return [
    // SIMULATED commission of the platform on the value of every completed order. Orders store no
    // commission, so the platform revenue is an estimate computed in the queries (never saved) and
    // always labelled as such. 25% is mid-range for a delivery marketplace that also delivers
    // (roughly 15-30% of the food subtotal). Changing it recomputes the whole history.
    'commission_rate' => (float) env('PLATFORM_COMMISSION_RATE', 0.25),

    // SIMULATED cost of a delivery, EUR per completed order. Used only by the AI assistant to show the margin
    // "after the simulated delivery cost": never in dashboards, never on a customer price, not a real cost.
    'simulated_delivery_cost' => (float) env('PLATFORM_SIM_DELIVERY_COST', 5.00),

    // Strategic Pricing Advisor: thresholds of work, explicit and not statistical (.claude/plans/PIANO_FEE_PIATTAFORMA.md)
    'advisor' => [
        'min_orders' => (int) env('ADVISOR_MIN_ORDERS', 200),
        'min_restaurants' => (int) env('ADVISOR_MIN_RESTAURANTS', 5),
        'min_months' => (int) env('ADVISOR_MIN_MONTHS', 3),
        'min_orders_per_month' => (int) env('ADVISOR_MIN_ORDERS_PER_MONTH', 30),
        'max_estimated_share' => (float) env('ADVISOR_MAX_ESTIMATED_SHARE', 0.5),
        'anomaly_ratio' => (float) env('ADVISOR_ANOMALY_RATIO', 0.5),
        'stability_tolerance' => (int) env('ADVISOR_STABILITY_TOLERANCE', 1),
        'max_grid' => (int) env('ADVISOR_MAX_GRID', 200),
        // an order under this amount is a "micro-order" (EUR)
        'micro_order_threshold' => (float) env('ADVISOR_MICRO_ORDER', 15.0),
        // weights of the compromise between the criteria of a recommendation (explicit hypotheses, not findings): revenue vs the 25%,
        // the burden on small restaurants, the dependence on the top 3 restaurants, the micro-orders that do not cover the delivery cost
        'weights' => ['revenue' => 1.0, 'small_burden' => 1.0, 'top_dependence' => 1.0, 'micro_cost' => 1.0],
    ],

    // seconds the aggregates of a filter combination stay cached (file cache)
    'cache_seconds' => (int) env('PLATFORM_CACHE_SECONDS', 600),
];
