<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Conversations of the AI assistant for signed-in accounts (.claude/plans/PIANO_ASSISTENTE_AI.md, G.3). Only the words of the
// person and the final answer are kept: never raw SQL results. Deleting the account deletes its conversations.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_conversations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 80)->default('');
            $table->string('locale', 5)->default('en');
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'last_message_at']);
        });

        Schema::create('agent_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('conversation_id')->constrained('agent_conversations')->cascadeOnDelete();
            $table->string('role', 10);
            $table->text('content');
            // what the answer was allowed to see when it was written: guest | customer | partner | admin (the level of the asker)
            $table->string('scope', 10)->default('guest');
            // the restaurants the asker owned at that moment (partner scope), so a lost restaurant hides the answer
            $table->json('scope_restaurants')->nullable();
            $table->string('model', 40)->nullable();
            $table->unsignedInteger('tokens_in')->default(0);
            $table->unsignedInteger('tokens_out')->default(0);
            $table->timestamp('created_at')->nullable();
            $table->index(['conversation_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_messages');
        Schema::dropIfExists('agent_conversations');
    }
};
