<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Promotions of a restaurant (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §3). Rules are typed columns (queryable,
// validated); only the parameters of the customer segment are JSON. The time state (scheduled, live, expired,
// exhausted) is derived, never stored. demo_key null = written by a person (or by a real order), never touched by the
// demo-data system (App\Demo\DemoRows).
//
// promotion_targets: what a promotion applies to, exactly one of plate_id and course per row; no included row with
//   scope "items" = the whole menu; excluded rows remove dishes or courses.
// promotion_redemptions: one row per promotion applied to an order, the source of the statistics. pending with the
//   order, paid after the charge, deleted when the payment fails. promotion_id restricts: a promotion with
//   redemptions is soft-deleted, never removed (the visitor cleanup and the demo pruning delete the redemptions first).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promotions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('kind', 16);
            $table->string('scope', 10);
            $table->decimal('value', 8, 2);
            $table->string('audience', 12)->default('all');
            $table->json('audience_params')->nullable();
            $table->decimal('min_subtotal', 8, 2)->nullable();
            $table->unsignedTinyInteger('min_items')->nullable();
            $table->boolean('stackable')->default(false);
            // UTC; null = from now on / without end
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            // bit 0 = Monday, as opening_hours.weekday; 127 = every day
            $table->unsignedTinyInteger('weekdays')->default(127);
            // time of Zurich; both null = all day; time_to <= time_from = across midnight
            $table->time('time_from')->nullable();
            $table->time('time_to')->nullable();
            $table->unsignedInteger('max_redemptions')->nullable();
            $table->unsignedSmallInteger('max_per_customer')->nullable();
            $table->decimal('budget', 10, 2)->nullable();
            // paid redemptions only, written by the order flow under lock (limits); statistics come from the redemptions
            $table->unsignedInteger('redemptions_count')->default(0);
            $table->decimal('discount_total', 10, 2)->default(0);
            $table->string('status', 10)->default('draft');
            $table->dateTime('activated_at')->nullable();
            $table->string('demo_key', 64)->nullable()->unique();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['restaurant_id', 'status']);
        });

        Schema::create('promotion_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('promotion_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plate_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('course', 20)->nullable();
            $table->boolean('excluded')->default(false);

            $table->unique(['promotion_id', 'plate_id', 'course', 'excluded']);
        });

        Schema::create('promotion_redemptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('promotion_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            // denormalised: statistics of a period per place without a join
            $table->foreignId('restaurant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('customer_email')->nullable();
            $table->decimal('discount', 10, 2);
            $table->decimal('eligible_subtotal', 10, 2);
            // first paid order of the customer at this place, written at payment (costly to rebuild later)
            $table->boolean('first_order')->default(false);
            $table->dateTime('served_at');
            $table->string('status', 10)->default('pending');
            $table->string('demo_key', 64)->nullable()->unique();
            $table->timestamps();

            $table->unique(['promotion_id', 'order_id']);
            $table->index(['promotion_id', 'status']);
            $table->index(['restaurant_id', 'created_at']);
            $table->index(['promotion_id', 'user_id']);
            $table->index(['promotion_id', 'customer_email']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promotion_redemptions');
        Schema::dropIfExists('promotion_targets');
        Schema::dropIfExists('promotions');
    }
};
