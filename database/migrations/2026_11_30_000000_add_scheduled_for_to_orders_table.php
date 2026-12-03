<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// departure of an order (.claude/plans/PIANO_PARTENZA_ORDINI.md): null = it leaves as soon as it is paid,
// otherwise the moment chosen by the customer or the next opening of a closed restaurant (UTC)
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dateTime('scheduled_for')->nullable()->after('fulfillment_status');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('scheduled_for');
        });
    }
};
