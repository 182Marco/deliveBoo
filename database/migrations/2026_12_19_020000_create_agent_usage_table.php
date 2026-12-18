<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Daily counters of the AI assistant per subject (`user:<id>` or `ip:<hmac>`): quotas and the spending cap (.claude/plans/PIANO_ASSISTENTE_AI.md, F).
// More reliable than counters in the file cache. No personal data: an IP is stored only as an HMAC.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_usage', function (Blueprint $table) {
            $table->id();
            $table->date('day');
            $table->string('subject', 80);
            $table->unsignedInteger('requests')->default(0);
            $table->unsignedBigInteger('tokens_in')->default(0);
            $table->unsignedBigInteger('tokens_out')->default(0);
            $table->unsignedBigInteger('tokens_cached')->default(0);
            $table->unsignedBigInteger('cost_micro_usd')->default(0);
            $table->timestamps();
            $table->unique(['day', 'subject']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_usage');
    }
};
