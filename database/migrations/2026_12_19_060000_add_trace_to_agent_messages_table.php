<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// what the assistant did on the way to an answer (reasoning summaries and the SELECTs it ran, never their rows): shown in the chat, kept with the message
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_messages', function (Blueprint $table) {
            $table->json('trace')->nullable()->after('findings');
        });
    }

    public function down(): void
    {
        Schema::table('agent_messages', function (Blueprint $table) {
            $table->dropColumn('trace');
        });
    }
};
