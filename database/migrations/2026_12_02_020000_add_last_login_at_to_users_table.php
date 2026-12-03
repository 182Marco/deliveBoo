<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// last sign-in of an account (App\Listeners\RecordLastLogin): one of the signals of a visitor's
// activity for the cleanup of the public demo after 90 days (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §9.14)
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dateTime('last_login_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('last_login_at');
        });
    }
};
