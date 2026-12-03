<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// "Saved" (.claude/plans/PIANO_PREFERITI.md): the hearts of a customer account on restaurants and plates.
// One row per pair (unique), removed with the account, the restaurant or the plate.
// created_at orders the "Saved" page (newest first).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saved_restaurants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'restaurant_id']);
        });

        Schema::create('saved_plates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plate_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'plate_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saved_plates');
        Schema::dropIfExists('saved_restaurants');
    }
};
