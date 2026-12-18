<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// the order proposal card of an assistant answer (validated by ProposalResolver), kept with the message so a reloaded chat shows it again
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_messages', function (Blueprint $table) {
            $table->json('proposal')->nullable()->after('content');
        });
    }

    public function down(): void
    {
        Schema::table('agent_messages', function (Blueprint $table) {
            $table->dropColumn('proposal');
        });
    }
};
