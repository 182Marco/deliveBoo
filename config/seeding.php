<?php

// Size of the generated demo catalog (database/seeders). "full" is the development dataset,
// "test" a small one with the same generator, forced by phpunit.xml to keep the suite fast.
return [
    'profile' => env('SEED_PROFILE', 'full'),

    // day the generated history ends on (YYYY-MM-DD, Zurich); empty = yesterday, the last complete day. Every date of the
    // seeders is relative to it (Database\Seeders\Support\SeedTime); on an installed demo the day saved in
    // demo_state wins. phpunit.xml fixes it so the suite does not change from one day to the next.
    'as_of' => env('SEED_AS_OF'),

    // password of every generated restaurateur (the historic accounts keep their own)
    'owner_password' => env('SEED_OWNER_PASSWORD', 'foodsy-demo'),
    // password of every registered synthetic customer (CustomerProfilesSeeder)
    'customer_password' => env('SEED_CUSTOMER_PASSWORD', 'foodsy-demo'),

    'profiles' => [
        'full' => [
            'new_owners' => 48,
            'romiti_new' => 30,
            'menu_min' => null,
            'menu_max' => null,
            'orders_scale' => 1.0,
            'customers' => 1500,
            // the most frequent synthetic customers that get an account (CustomerProfilesSeeder)
            'registered_customers' => 300,
            // Mario Rossi's history: probability of a lunch or dinner order on a day (1.0 = about 250 orders)
            'mario_scale' => 1.0,
            // the demo restaurateur's group (DemoOwnerHistorySeeder): history of the last `months` whole months
            // (install month included), at least min_monthly orders a month in every restaurant, customers per
            // restaurant in the city pools
            'owner_history' => ['months' => 35, 'min_monthly' => 100, 'scale' => 1.0, 'pool_per_restaurant' => 1100],
        ],
        // the public demo on a free plan (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §9.16): the same story as "full"
        // (all of Romiti's restaurants, Mario, segments) with smaller volumes and customer pools
        'public' => [
            'new_owners' => 16,
            'romiti_new' => 30,
            'menu_min' => null,
            'menu_max' => null,
            'orders_scale' => 0.4,
            'customers' => 600,
            'registered_customers' => 150,
            'mario_scale' => 1.0,
            'owner_history' => ['months' => 35, 'min_monthly' => 35, 'scale' => 0.33, 'pool_per_restaurant' => 380],
        ],
        'test' => [
            'new_owners' => 2,
            'romiti_new' => 2,
            'menu_min' => 6,
            'menu_max' => 12,
            'orders_scale' => 0.1,
            'customers' => 20,
            'registered_customers' => 5,
            'mario_scale' => 0.15,
            'owner_history' => ['months' => 3, 'min_monthly' => 4, 'scale' => 0.03, 'pool_per_restaurant' => 12],
            // one budget pizzeria, one vegan kitchen and a starred restaurant (with champagne)
            'concepts' => [['Pizzeria Il Vicoletto', 'Germoglio Vegan Kitchen'], ['Aurora Cucina d\'Autore']],
        ],
    ],
];
