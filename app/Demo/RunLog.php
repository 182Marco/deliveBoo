<?php

namespace App\Demo;

// The record of the demo jobs (§9.8): "run:<task>" = last run of each task, "run_history" = the last
// HISTORY runs of every task. Counts and durations only, never rows nor personal data (public logs).
final class RunLog
{
    public const HISTORY = 200;

    public static function record(string $task, bool $ok, float $seconds, array $counts = [], ?string $error = null): void
    {
        $entry = [
            'task' => $task,
            'at' => now()->utc()->toIso8601String(),
            'ok' => $ok,
            'seconds' => round($seconds, 2),
            'counts' => $counts,
        ] + ($error !== null ? ['error' => mb_substr($error, 0, 200)] : []);

        DemoState::put("run:{$task}", $entry + ['last_ok' => $ok ? $entry['at'] : (self::last($task)['last_ok'] ?? null)]);
        $history = DemoState::get('run_history', []);
        $history[] = $entry;
        DemoState::put('run_history', array_slice($history, -self::HISTORY));
    }

    /** the last run of a task, null if it never ran */
    public static function last(string $task): ?array
    {
        return DemoState::get("run:{$task}");
    }

    public static function history(): array
    {
        return DemoState::get('run_history', []);
    }
}
