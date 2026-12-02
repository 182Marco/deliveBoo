<?php

namespace App\Demo;

use Illuminate\Support\Facades\DB;

// Shared lock of cron, deploy, install and manual runs (§9.8): the "lock" row of demo_state, taken with
// one atomic UPDATE (free, expired or already ours). The lock of a dead job expires after
// demo_data.lock_minutes. GitHub's "concurrency" covers only one workflow: this covers all of them.
final class DemoLock
{
    public const KEY = 'lock';

    public static function acquire(string $owner, ?int $minutes = null): bool
    {
        $now = now()->utc();
        $expires = $now->copy()->addMinutes($minutes ?? (int) config('demo_data.lock_minutes'));
        DB::table(DemoState::TABLE)->insertOrIgnore([
            'key' => self::KEY, 'owner' => null, 'expires_at' => null, 'created_at' => $now, 'updated_at' => $now,
        ]);

        DB::table(DemoState::TABLE)
            ->where('key', self::KEY)
            ->where(fn ($q) => $q->whereNull('owner')
                ->orWhere('owner', $owner)
                ->orWhere('expires_at', '<=', $now->toDateTimeString()))
            ->update(['owner' => $owner, 'expires_at' => $expires->toDateTimeString(), 'updated_at' => $now]);

        // read back instead of trusting the affected rows: MySQL reports 0 when nothing changed
        return (self::holder()['owner'] ?? null) === $owner;
    }

    /** try every $pollSeconds until the lock is ours or $waitSeconds have passed */
    public static function acquireWaiting(string $owner, int $waitSeconds, ?int $minutes = null, int $pollSeconds = 5): bool
    {
        $deadline = microtime(true) + $waitSeconds;
        while (! self::acquire($owner, $minutes)) {
            if (microtime(true) + $pollSeconds > $deadline) {
                return false;
            }
            sleep($pollSeconds);
        }

        return true;
    }

    public static function release(string $owner): bool
    {
        return DB::table(DemoState::TABLE)->where('key', self::KEY)->where('owner', $owner)
            ->update(['owner' => null, 'expires_at' => null, 'updated_at' => now()]) > 0;
    }

    /** the current holder, null when the lock is free or expired */
    public static function holder(): ?array
    {
        $row = DB::table(DemoState::TABLE)->where('key', self::KEY)->first(['owner', 'expires_at']);
        if (! $row || $row->owner === null || $row->expires_at <= now()->utc()->toDateTimeString()) {
            return null;
        }

        return ['owner' => $row->owner, 'expires_at' => $row->expires_at];
    }
}
