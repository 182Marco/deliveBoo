<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The promotions applied the last time the bag was priced (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §7.2): ids
// only, written by CartService::snapshot, so a promotion that ended, was paused or ran out while it was in the bag
// becomes the notice "promoEnded" once. null = never priced with a promotion.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('carts', function (Blueprint $table) {
            $table->json('promotions')->nullable()->after('notice');
        });
    }

    public function down(): void
    {
        Schema::table('carts', function (Blueprint $table) {
            $table->dropColumn('promotions');
        });
    }
};
