<?php

namespace App\Agent;

use App\Agent\Schema\Check;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** The assistant answers only while its database perimeter is sound (App\Agent\Schema\Check); the verdict is kept for a few minutes. Fail closed. */
final class Health
{
    public static function ok(): bool
    {
        if (DB::getDriverName() !== 'pgsql') {
            return false;
        }

        // the verdict belongs to one database: one restored under the same name has another oid and is checked again at once
        $database = (int) DB::selectOne('SELECT oid::bigint AS oid FROM pg_database WHERE datname = current_database()')->oid;
        $known = Cache::get('agent.health');
        if ($known === false || (int) $known === $database) {
            return (bool) $known;
        }
        try {
            $problems = Check::run();
            foreach ($problems as $p) {
                logger()->error('AI assistant switched off: '.$p);
            }
            $ok = $problems === [];
        } catch (\Throwable $e) {
            report($e);
            $ok = false;
        }
        Cache::put('agent.health', $ok ? $database : false, 300);

        return $ok;
    }

    public static function forget(): void
    {
        Cache::forget('agent.health');
    }
}
