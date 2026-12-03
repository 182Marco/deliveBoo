<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Dish customisation (.claude/plans/PIANO_PERSONALIZZAZIONE.md): the same plate with different options is a
// different line of the bag and of the order. options_key is the canonical text of the options
// (App\Plates\PlateOptions::key(), '' = the plate as on the menu), part of the unique line key.
// cart_items.options keeps only ids (prices are always read from the db); order_plate.options is the
// snapshot of names and surcharges paid, and unit_price already includes the extras.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cart_items', function (Blueprint $table) {
            $table->json('options')->nullable()->after('quantity');
            $table->string('options_key', 191)->default('')->after('options');
            // MySQL uses the composite unique index for the foreign key: give it its own first
            $table->index('cart_id');
        });
        Schema::table('cart_items', function (Blueprint $table) {
            $table->dropUnique(['cart_id', 'plate_id']);
            $table->unique(['cart_id', 'plate_id', 'options_key']);
        });

        Schema::table('order_plate', function (Blueprint $table) {
            $table->json('options')->nullable()->after('unit_price');
            $table->string('options_key', 191)->default('')->after('options');
            $table->index('order_id');
        });
        Schema::table('order_plate', function (Blueprint $table) {
            $table->dropUnique(['order_id', 'plate_id']);
            $table->unique(['order_id', 'plate_id', 'options_key']);
        });
    }

    public function down(): void
    {
        Schema::table('order_plate', function (Blueprint $table) {
            $table->dropUnique(['order_id', 'plate_id', 'options_key']);
            $table->unique(['order_id', 'plate_id']);
        });
        Schema::table('order_plate', function (Blueprint $table) {
            $table->dropIndex(['order_id']);
            $table->dropColumn(['options', 'options_key']);
        });

        Schema::table('cart_items', function (Blueprint $table) {
            $table->dropUnique(['cart_id', 'plate_id', 'options_key']);
            $table->unique(['cart_id', 'plate_id']);
        });
        Schema::table('cart_items', function (Blueprint $table) {
            $table->dropIndex(['cart_id']);
            $table->dropColumn(['options', 'options_key']);
        });
    }
};
