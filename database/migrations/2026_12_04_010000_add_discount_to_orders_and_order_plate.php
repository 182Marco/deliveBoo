<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Discounts on orders (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §3). orders.price stays the amount charged, so
// the statistics (OrderMetrics::GROSS, net value collected) do not change. Only Api\OrderController writes these columns.
//   orders.subtotal  before the discounts; null = order written before the promotions (equal to price)
//   orders.discount  total discount of the order
//   order_plate.discount / promotion_id  discount of the line and the promotion that gave it, kept on the receipt even
//   if the promotion changes; unit_price stays the list price paid before the discount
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
