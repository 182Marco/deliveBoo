<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Audit trail of every statement the AI agent ran or was refused (.claude/plans/PIANO_ASSISTENTE_AI.md, E.7 and G.3).
// No foreign key to users: the trail outlives the account for the retention period (config agent.retention).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_query_logs', function (Blueprint $table) {
            $table->id();
            $table->uuid('request_id')->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('level', 12);
            $table->uuid('conversation_id')->nullable();
            $table->text('sql');
            $table->string('ast_hash', 16)->nullable();
            $table->string('outcome', 12);
            $table->string('reject_reason', 24)->nullable();
            $table->unsignedInteger('rows')->default(0);
            $table->unsignedInteger('ms')->default(0);
            $table->double('plan_cost')->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_query_logs');
    }
};
