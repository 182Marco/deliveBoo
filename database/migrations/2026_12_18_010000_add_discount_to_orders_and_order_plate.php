<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// What a promotion took off an order (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §3). Additive: the code that does
// not know them keeps working, so a release can be rolled back without touching the schema.
//
// orders.price stays the amount charged (net), so the existing statistics keep summing the money really collected.
//   orders.subtotal = the price before the discounts (null for the orders made before the promotions: same as price),
//   orders.discount = the total discount.
// order_plate.unit_price stays the list price paid before the discount; order_plate.discount is the discount of the
//   whole line and promotion_id the promotion that gave it (set null if the promotion is ever removed).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('subtotal', 10, 2)->nullable()->after('price');
            $table->decimal('discount', 10, 2)->default(0)->after('subtotal');
        });

        Schema::table('order_plate', function (Blueprint $table) {
            $table->decimal('discount', 10, 2)->default(0);
            $table->foreignId('promotion_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('order_plate', function (Blueprint $table) {
            $table->dropConstrainedForeignId('promotion_id');
            $table->dropColumn('discount');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['subtotal', 'discount']);
        });
    }
};
