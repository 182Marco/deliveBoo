<?php

namespace App\Agent\Quota;

use App\Agent\RunResult;
use App\Agent\Sql\Actor;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Who may still ask, and what it costs. Subjects: `user:<id>` for a logged-in account, `ip:<hmac>` for guests and for the shared demo accounts
 * (their credentials are public, so the account says nothing about the person). Counters per day in `agent_usage`; the per-hour limit is a
 * named rate limiter (AppServiceProvider). A site-wide spending cap switches the assistant off for the rest of the day.
 */
final class UsageMeter
{
    public function subject(Actor $actor, ?User $user, Request $request): string
    {
        if ($actor->userId !== null && ! ($user && $user->isDemoAccount())) {
            return 'user:'.$actor->userId;
        }

        return 'ip:'.substr(hash_hmac('sha256', (string) $request->ip(), (string) config('app.key')), 0, 32);
    }

    /** @return string|null why not (daily_quota | budget), null = go ahead */
    public function denial(Actor $actor, string $subject, ?\DateTimeInterface $now = null): ?string
    {
        $day = ($now ?? now())->format('Y-m-d');
        $cap = (float) config('agent.quota.daily_budget_usd');
        if ($cap > 0 && DB::table('agent_usage')->where('day', $day)->sum('cost_micro_usd') >= $cap * 1_000_000) {
            return 'budget';
        }
        $used = (int) DB::table('agent_usage')->where('day', $day)->where('subject', $subject)->value('requests');

        return $used >= (int) config("agent.quota.per_day.{$actor->level}", 30) ? 'daily_quota' : null;
    }

    public function record(string $subject, string $model, RunResult $result, ?\DateTimeInterface $now = null): void
    {
        $day = ($now ?? now())->format('Y-m-d');
        $u = $result->usage;
        $cost = (int) round(self::costMicroUsd($model, $u));
        $cached = $u['cache_read'] + $u['cache_write'];
        // an upsert that adds: two answers finishing together never lose a count
        DB::statement(
            'INSERT INTO agent_usage (day, subject, requests, tokens_in, tokens_out, tokens_cached, cost_micro_usd, created_at, updated_at) VALUES (?, ?, 1, ?, ?, ?, ?, ?, ?) '
            .'ON CONFLICT (day, subject) DO UPDATE SET requests = agent_usage.requests + 1, tokens_in = agent_usage.tokens_in + EXCLUDED.tokens_in, tokens_out = agent_usage.tokens_out + EXCLUDED.tokens_out, '
            .'tokens_cached = agent_usage.tokens_cached + EXCLUDED.tokens_cached, cost_micro_usd = agent_usage.cost_micro_usd + EXCLUDED.cost_micro_usd, updated_at = EXCLUDED.updated_at',
            [$day, $subject, $u['input'], $u['output'], $cached, $cost, now(), now()],
        );
    }

    /** @param array{input: int, output: int, cache_read: int, cache_write: int} $u  @return float millionths of a dollar */
    public static function costMicroUsd(string $model, array $u): float
    {
        $p = config("agent.pricing.{$model}") ?? config('agent.pricing.default');

        // price per million tokens in dollars = micro-dollars per token
        return $u['input'] * $p['input'] + $u['output'] * $p['output'] + $u['cache_read'] * $p['cache_read'] + $u['cache_write'] * $p['cache_write'];
    }
}
