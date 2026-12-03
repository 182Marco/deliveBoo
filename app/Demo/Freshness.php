<?php

namespace App\Demo;

use Carbon\Carbon;
use Carbon\CarbonInterface;

// How fresh the demo data is (§9.8, «Segnalazione»): the card «Demo data» of /platform and foodsy:demo:status.
// GitHub may switch the daily workflow off after 60 days without activity in the repository: the next run catches up,
// but meanwhile the admin sees how many days ago the last generation succeeded, in red after demo_data.stale_after_days.
final class Freshness
{
    /** null when the database is not an installed demo */
    public static function summary(?CarbonInterface $now = null): ?array
    {
        $now ??= now();
        if (! DemoState::available() || (DemoState::install()['status'] ?? null) !== DemoGuard::INSTALLED) {
            return null;
        }
        $last = RunLog::last('refresh')['last_ok'] ?? null;
        $days = $last === null ? null : (int) Timeline::date(Carbon::parse($last))->diffInDays(Timeline::date($now), true);

        return [
            'last_update' => $last,
            'days' => $days,
            'horizon' => DemoState::get(Continuation::HORIZON),
            'stale' => $days === null || $days > (int) config('demo_data.stale_after_days'),
        ];
    }
}
