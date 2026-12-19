<?php

// Demo data that stays current (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §9): the history written at install
// never changes, the daily foodsy:cron generates the missing days and prunes beyond the retention.
// Every writing command also needs the marker in the database (demo_state "install"): App\Demo\DemoGuard.
return [
    // layer 1: master switch of every writing demo command (install, adopt, refresh, maintain)
    'refresh' => (bool) env('DEMO_DATA_REFRESH', false),

    // layer 3: with APP_ENV=production the demo commands also need this (the public portfolio is a demo)
    'instance' => (bool) env('DEMO_INSTANCE', false),

    // cleanup of the data created by visitors of the public demo (§9.14): only on a demo instance
    'visitor_cleanup' => (bool) env('DEMO_VISITOR_CLEANUP', false),

    // whole months of history, the install month included: installed on 2026-11-23 → epoch 2024-01-01
    'history_months' => 35,

    // the orders of the restaurants that are not the demo owner's are kept this many days (the seeded window is seeding.others_window_days)
    'others_keep_days' => 100,

    // demo detail kept for this many whole months, older months only as monthly aggregates (§9.12)
    'retention_months' => 36,

    // visitors (and rows written with the shared demo accounts) inactive for longer are removed (§9.14)
    'visitor_retention_days' => 90,
    // a cleanup that would delete more than this in one run stops without deleting anything (missing marker?)
    'visitor_max_users' => 200,
    'visitor_max_orders' => 5000,

    // foodsy:cron (§9.8): generation every N days, maintenance (pruning, ANALYZE, size) every N days
    'generate_every_days' => 1,
    'maintenance_every_days' => 7,
    // days generated at most in one run (the next run continues) and soft time limit of a run
    'max_catchup_days' => 120,
    'max_run_seconds' => 900,
    // foodsy:demo:status and the card «Demo data» of /platform turn red when the last generation is older than this
    'stale_after_days' => 4,

    // shared lock of cron, deploy and install (App\Demo\DemoLock): a dead job's lock expires after this
    'lock_minutes' => 30,

    // foodsy:cron: waits between the attempts to reach the database (then exit 1, the next day catches up)
    'cron_retry_seconds' => [5, 15, 45],
    // database size thresholds in MB (§9.13), set after the hosting test; null = not checked
    'db_warn_mb' => env('DEMO_DB_WARN_MB'),
    'db_max_mb' => env('DEMO_DB_MAX_MB'),
];
