<?php

use App\Cart;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// abandoned carts (Cart::prunable, .claude/plans/PIANO_CARRELLO.md): needs the scheduler (`php artisan schedule:run` every minute)
Schedule::command('model:prune', ['--model' => [Cart::class]])->daily();

// the daily job of the demo data (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §9.8): on the public demo GitHub Actions
// runs it (.github/workflows/demo-cron.yml), in development by hand; this entry is for whoever uses schedule:run.
// Without an installed demo or with DEMO_DATA_REFRESH=false it does nothing.
Schedule::command('foodsy:cron')->dailyAt('04:23')->timezone('Europe/Zurich');
