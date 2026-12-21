<?php

use App\Agent\Schema\SchemaBuilder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// The admin-only views of the platform fees (admin_fee_tiers, admin_fee_settings) were added to the Manifest after the agent
// schema was first built (.claude/plans/PIANO_FEE_PIATTAFORMA.md). A database that already has the schema `agent` gets it rebuilt
// from the Manifest (idempotent, the keys stay); a database without it (agent never installed, MySQL, SQLite) is left alone: a
// fresh one builds everything in 2026_12_19_000000, which runs after the fee tables exist.
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql' || ! DB::selectOne("SELECT 1 AS present FROM pg_namespace WHERE nspname = 'agent'")) {
            return;
        }
        // 2026_12_19_000000 has just built the current Manifest on a fresh database: nothing to add
        if (DB::selectOne("SELECT 1 AS present FROM pg_views WHERE schemaname = 'agent' AND viewname = 'admin_fee_tiers'")) {
            return;
        }
        SchemaBuilder::apply();
    }

    public function down(): void
    {
        // the views stay: they are part of the Manifest
    }
};
