<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Promotions of a restaurant (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §3). The rules are typed columns; only the
// parameters of the customer segment are JSON. The temporal state (scheduled / live / expired) is never stored: it is
// derived from the dates. status is draft / active / paused and is written only by the controllers.
//
// promotion_targets: the dishes or the courses a promotion acts on (or leaves out). No included row with scope = items
//   means the whole menu.
// promotion_redemptions: one row per order that used a promotion; the source of the campaign statistics. It is
//   pending with the order and paid after the charge.
// demo_key (§9.3): null = written by a person or by a real order, never touched by the demo automation.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promotions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            // percent | amount_off | special_price
            $table->string('kind', 16);
            // items (dishes, courses, whole menu) | order (on the total)
            $table->string('scope', 10)->default('items');
            // % (1-90), euros off, or the fixed price of a dish
            $table->decimal('value', 8, 2);
            // all | new | regular | frequent | occasional | lapsed | top_spenders | low_spenders
            $table->string('audience', 12)->default('all');
            $table->json('audience_params')->nullable();
            $table->decimal('min_subtotal', 8, 2)->nullable();
            $table->unsignedTinyInteger('min_items')->nullable();
            $table->boolean('stackable')->default(false);
            // UTC; null = from now / no end
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            // bit 0 = Monday, as opening_hours.weekday; 127 = every day
            $table->unsignedTinyInteger('weekdays')->default(127);
            // Zurich time; both null = all day; time_to <= time_from crosses midnight
            $table->time('time_from')->nullable();
            $table->time('time_to')->nullable();
            $table->unsignedInteger('max_redemptions')->nullable();
            $table->unsignedSmallInteger('max_per_customer')->nullable();
            // euros of discount at most, over the whole campaign
            $table->decimal('budget', 10, 2)->nullable();
            // written only by the order flow under lock, counting the paid redemptions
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
            // exactly one of plate_id and course (checked by the application)
            $table->foreignId('plate_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('course', 20)->nullable();
            $table->boolean('excluded')->default(false);
            // "p:<plate id>" or "c:<course>", filled by PromotionTarget: a unique index over plate_id and course would not
            // work, a NULL is never equal to another NULL. A dish or a course is either included or excluded, not both.
            $table->string('target_key', 40);

            $table->unique(['promotion_id', 'target_key']);
        });

        Schema::create('promotion_redemptions', function (Blueprint $table) {
            $table->id();
            // a promotion with redemptions is never really deleted (soft delete): its history stays
            $table->foreignId('promotion_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            // denormalised: campaign queries by restaurant and period without a join
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('customer_email')->nullable();
            // the discount attributed to this promotion in the order
            $table->decimal('discount', 10, 2);
            // the value of the lines (or of the order) the promotion acted on: the real discount rate
            $table->decimal('eligible_subtotal', 10, 2);
            // first paid order of the customer at the restaurant, written at payment (costly to rebuild later)
            $table->boolean('first_order')->default(false);
            // the departure time used to evaluate the calendar
            $table->dateTime('served_at');
            // pending | paid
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
