<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// demo_key (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §9.3): null = a row written by a person (visitor, real
// order, edit of a restaurateur); a value = a row owned by the demo-data system, and at the same time
// its idempotency key (deterministic, e.g. "ord:<restaurant>:<date>:<n>"). Automatic updates and
// deletions touch only rows with a demo_key (App\Demo\DemoRows).
return new class extends Migration
{
    // App\Demo\DemoRows::TABLES must list the same tables
    private const TABLES = ['users', 'restaurants', 'plates', 'orders', 'reviews'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('demo_key', 64)->nullable()->unique();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) use ($name) {
                $table->dropUnique($name.'_demo_key_unique');
                $table->dropColumn('demo_key');
            });
        }
    }
};
