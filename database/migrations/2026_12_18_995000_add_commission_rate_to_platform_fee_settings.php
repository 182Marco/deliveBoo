<?php

use App\Agent\Schema\SchemaBuilder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// The configurable percentage commission (.claude/plans/PIANO_FEE_UX.md, I1). NULL = the default of config platform.commission_rate,
// so every database that exists today keeps exactly the numbers it had. Additive and nullable: safe to deploy.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_fee_settings', function (Blueprint $table) {
            $table->decimal('commission_rate', 5, 4)->nullable()->after('model');
        });

        // the agent sees the settings through the view admin_fee_settings (Manifest): rebuilt from the Manifest where the agent
        // schema exists, as 2026_12_21 does. A fresh database builds it later from the Manifest.
        if ($this->agentSchemaExists()) {
            SchemaBuilder::apply();
        }
    }

    public function down(): void
    {
        // the view depends on the column: it is dropped first (the agent schema is rebuilt from the Manifest, which no longer has it)
        if ($this->agentSchemaExists()) {
            DB::statement('DROP VIEW IF EXISTS agent.admin_fee_settings');
        }
        Schema::table('platform_fee_settings', function (Blueprint $table) {
            $table->dropColumn('commission_rate');
        });
    }

    private function agentSchemaExists(): bool
    {
        return DB::getDriverName() === 'pgsql'
            && (bool) DB::selectOne("SELECT 1 AS present FROM pg_namespace WHERE nspname = 'agent'");
    }
};
