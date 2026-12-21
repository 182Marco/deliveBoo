<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Platform fee configuration (.claude/plans/PIANO_FEE_PIATTAFORMA.md). It is the admin's configuration, not
// demo data: no demo_key, never written by the demo jobs (refresh, maintain, cron, reshape, visitors).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_fee_tiers', function (Blueprint $table) {
            $table->id();
            // fixed = EUR per order by order amount; progressive = share of the restaurant's monthly turnover
            $table->string('kind', 12);
            $table->decimal('from_amount', 12, 2);
            // NULL = no upper limit (the last bracket)
            $table->decimal('to_amount', 12, 2)->nullable();
            // EUR for fixed, fraction 0..1 for progressive
            $table->decimal('value', 8, 4);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['kind', 'from_amount']);
        });

        // one row: the active model and the admin's constraints (NULL = no constraint)
        Schema::create('platform_fee_settings', function (Blueprint $table) {
            $table->id();
            $table->string('model', 12)->default('legacy');
            $table->decimal('max_effective_rate', 5, 4)->nullable();
            $table->decimal('min_margin_per_order', 8, 2)->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_fee_settings');
        Schema::dropIfExists('platform_fee_tiers');
    }
};
