<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// state of the demo-data system (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §9.2–9.8): one row per key
// ("install" = epoch and status, "horizon:<stream>", "run:<task>", "lock"...). "owner" and
// "expires_at" are used only by the "lock" row (App\Demo\DemoLock: one atomic UPDATE).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('demo_state', function (Blueprint $table) {
            $table->string('key', 64)->primary();
            $table->json('value')->nullable();
            $table->string('owner', 100)->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('demo_state');
    }
};
