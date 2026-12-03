<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Monthly aggregates that outlive the detail (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §9.12), written only
// by foodsy:demo:maintain (App\Demo\MonthlyStats) and read by the analytics for the frozen months (App\Analytics\Archive).
// No foreign key towards orders or promotions: they must survive the pruning of what they summarise.
//
// stats_monthly: one row per (scope_key, month), month = UTC calendar month as the analytics buckets ("2026-03").
//   scope_key "r:<id>" one restaurant ("r:none" orders whose restaurant was deleted), "o:<id>" all the restaurants
//   of an owner, "all" the platform. Distinct customers are exact for each row and never summed across rows.
//   status open = recomputed at every upkeep, frozen = verified and final (the detail may then be pruned);
//   pruned_at = the prunable demo detail of the month is gone; checksum = "<orders>:<sum of prices>" of the detail used.
// promotion_stats: one row per campaign, ready for phase D (filled by App\Demo\Campaigns and the promotion engine).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stats_monthly', function (Blueprint $table) {
            $table->id();
            $table->string('scope_key', 32);
            $table->char('month', 7);
            // the restaurants of visitors are deleted (§9.14): their rows go with them; demo restaurants are never deleted
            $table->foreignId('restaurant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('completed_orders')->default(0);
            $table->decimal('completed_value', 12, 2)->default(0);
            $table->unsignedInteger('in_progress_orders')->default(0);
            $table->decimal('in_progress_value', 12, 2)->default(0);
            $table->unsignedInteger('cancelled_orders')->default(0);
            $table->decimal('cancelled_value', 12, 2)->default(0);
            $table->unsignedInteger('failed_orders')->default(0);
            $table->decimal('failed_value', 12, 2)->default(0);
            $table->unsignedInteger('gross_orders')->default(0);
            $table->decimal('gross_value', 12, 2)->default(0);
            $table->unsignedInteger('customers')->default(0);
            $table->unsignedInteger('new_customers')->default(0);
            $table->unsignedInteger('reviews')->default(0);
            $table->unsignedInteger('rating_sum')->default(0);
            $table->unsignedInteger('delivered')->default(0);
            $table->unsignedBigInteger('delivery_minutes_sum')->default(0);
            $table->string('status', 10)->default('open');
            $table->string('checksum', 64)->nullable();
            $table->dateTime('frozen_at')->nullable();
            $table->dateTime('pruned_at')->nullable();
            $table->timestamps();

            $table->unique(['scope_key', 'month']);
            $table->index(['status', 'month']);
            $table->index(['month', 'owner_id']);
        });

        Schema::create('promotion_stats', function (Blueprint $table) {
            $table->id();
            $table->string('promotion_key', 64)->unique();
            // the promotion may be deleted (pruning, a partner): a copy of what it was stays here
            $table->unsignedBigInteger('promotion_id')->nullable()->index();
            $table->foreignId('restaurant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('type', 32);
            $table->decimal('value', 8, 2)->nullable();
            $table->string('scope', 32)->nullable();
            $table->string('audience', 32)->nullable();
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->unsignedInteger('redemptions')->default(0);
            $table->unsignedInteger('customers')->default(0);
            $table->unsignedInteger('new_customers')->default(0);
            $table->unsignedInteger('repeat_customers')->default(0);
            $table->decimal('discount_total', 12, 2)->default(0);
            $table->decimal('gross_value', 12, 2)->default(0);
            $table->decimal('paid_value', 12, 2)->default(0);
            $table->string('status', 10)->default('open');
            $table->string('checksum', 64)->nullable();
            $table->dateTime('frozen_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promotion_stats');
        Schema::dropIfExists('stats_monthly');
    }
};
