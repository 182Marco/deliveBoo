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

        return (bool) Cache::remember('agent.health', 300, function () {
            try {
                $problems = Check::run();
                foreach ($problems as $p) {
                    logger()->error('AI assistant switched off: '.$p);
                }

                return $problems === [];
            } catch (\Throwable $e) {
                report($e);

                return false;
            }
        });
    }

    public static function forget(): void
    {
        Cache::forget('agent.health');
    }
}
