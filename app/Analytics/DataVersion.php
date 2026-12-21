<?php

namespace App\Analytics;

use App\Demo\DemoState;
use App\Demo\RunLog;
use Illuminate\Support\Facades\DB;

/**
 * A cheap fingerprint of the data the analytics read: part of every cache key (Period::cacheKey), so that new
 * orders, a demo refresh or maintenance (which write rows without telling the cache) and a change of fees never
 * show figures older than the data. One read per request (kept in the container, rebuilt for every request).
 */
final class DataVersion
{
    private const INSTANCE = 'analytics.data-version';

    public static function current(): string
    {
        if (! app()->bound(self::INSTANCE)) {
            $orders = DB::table('orders')->selectRaw('COUNT(*) AS n, MAX(id) AS last_id, MAX(created_at) AS last_at, MAX(updated_at) AS changed_at')->first();
            $months = DB::table('stats_monthly')->selectRaw('COUNT(*) AS n, MAX(updated_at) AS changed_at')->first();
            $runs = DemoState::available() ? array_map(fn (string $task) => RunLog::last($task), ['refresh', 'maintain', 'prune']) : [];
            app()->instance(self::INSTANCE, substr(md5(json_encode([$orders, $months, Archive::boundary()?->toDateString(), $runs])), 0, 12));
        }

        return app(self::INSTANCE);
    }

    public static function forget(): void
    {
        app()->forgetInstance(self::INSTANCE);
    }
}
