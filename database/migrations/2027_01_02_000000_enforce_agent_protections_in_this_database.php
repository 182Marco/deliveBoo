<?php

use App\Agent\Provision\Roles;
use App\Agent\Schema\Check;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// The roles of the AI agent belong to the whole cluster, but the settings of its sessions and the functions revoked from PUBLIC belong to ONE
// database. 2026_12_19_000000 runs App\Agent\Provision\Roles only when a role is missing, so a second database of the same cluster was left
// open (pg_sleep, advisory locks, pg_terminate_backend). Here they are applied to this database whether the roles exist or not.
// A superuser (development, CI) does it here; the ordinary role of production cannot, so it verifies and refuses to go on.
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $me = DB::selectOne('SELECT current_user AS name, rolsuper AS super FROM pg_roles WHERE rolname = current_user');
        if ($me->super) {
            // null: the role is shared with the other databases, its password is not this migration's to change
            foreach (Roles::statements($me->name, DB::getDatabaseName(), null) as $sql) {
                DB::unprepared($sql);
            }
        }

        if ($problems = Check::protections()) {
            throw new RuntimeException('The AI agent is not protected in this database: '.implode('; ', $problems)
                .'. Run deploy/scripts/pg_agent_roles.sh --apply (production) or `php artisan foodsy:agent:roles` as a superuser, then migrate again.');
        }
    }

    public function down(): void
    {
        // the protections stay: taking them away would open the database again
    }
};
