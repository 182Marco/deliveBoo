<?php

namespace App\Agent\Sql;

use App\Agent\Schema\Manifest;
use App\Agent\Trace\SqlTrace;
use App\Analytics\DataVersion;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Short-lived cache of the results of run_sql (config agent.sql.cache_seconds, 0 = off). Only RunSqlTool gives it to the executor: order
 * proposals, the review scan, the checks and the console always read live.
 *
 * A hit skips the row-level security, so the key holds everything the database would have decided on: account, level, role and restaurants
 * owned, READ NOW from the tables (a ban, a lost role or a sold restaurant changes the key at once), the limits, the perimeter (Manifest and
 * allowed functions) and the database. DataVersion is in the key too: new or changed orders and a run of the demo cron are a new key, nothing to clear.
 * Other changes (menu, reviews, promotions) show after the TTL at most; what must never be old is in LIVE.
 */
final class ResultCache
{
    public const HIT = 'cache_hit';

    public const MISS = 'cache_miss';

    /** allergens, diets and ingredients (safety) and the fees the administrator is editing: never from the cache */
    private const LIVE = '/\b(\w*allergen\w*|\w*dietary_tags|\w*ingredients|admin_fee_\w+)\b/i';

    /** entries are overwritten, not accumulated: the file store never removes an expired key nobody asks for again */
    private const SLOTS = 256;

    private static ?string $perimeter = null;

    /** null = this statement must not be cached */
    public function key(string $sql, Actor $actor, ?int $maxBytes, string $connection): ?string
    {
        if ($this->seconds() <= 0 || preg_match(self::LIVE, $sql)) {
            return null;
        }
        try {
            return SqlTrace::quietly(function () use ($sql, $actor, $maxBytes, $connection) {
                $scope = $this->scope($actor);

                return $scope === null ? null : hash('sha256', json_encode([
                    $scope, hash('sha256', self::normalize($sql)), self::perimeter(), DataVersion::current(), config('agent.sql'), $maxBytes,
                    array_intersect_key((array) config("database.connections.{$connection}"), ['host' => 1, 'port' => 1, 'database' => 1, 'username' => 1]),
                ], JSON_THROW_ON_ERROR));
            });
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    public function get(string $key): ?QueryResult
    {
        try {
            $stored = Cache::get($this->slot($key));
            $data = is_string($stored) ? json_decode(Crypt::decryptString($stored), true, 512, JSON_THROW_ON_ERROR) : null;
            // the slot is shared: only the full key says whose result this is; the expiry is checked here as well
            if (! is_array($data) || ! hash_equals($key, (string) ($data['key'] ?? '')) || ($data['until'] ?? 0) <= now()->getTimestamp()) {
                return null;
            }

            return new QueryResult($data['columns'], $data['rows'], $data['truncated'], 0, (float) $data['cost'], $data['limit']);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** only results of statements that succeeded get here (SqlExecutor::run) */
    public function put(string $key, QueryResult $r): void
    {
        try {
            $json = json_encode(['key' => $key, 'until' => now()->getTimestamp() + $this->seconds(), 'columns' => $r->columns, 'rows' => $r->rows,
                'truncated' => $r->truncated, 'cost' => $r->planCost, 'limit' => $r->limit], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE);
            // business figures of one account: encrypted at rest
            Cache::put($this->slot($key), Crypt::encryptString($json), $this->seconds());
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Same statement written with other spaces or capitals = same key. Text between quotes is left alone; comments, dollar quotes and
     * backslashes change what a space or a quote means, so such a statement is compared as it is.
     */
    public static function normalize(string $sql): string
    {
        if (preg_match('/--|\/\*|\$|\\\\/', $sql)) {
            return $sql;
        }
        $parts = preg_split('/(\'(?:[^\']|\'\')*\'|"(?:[^"]|"")*")/', $sql, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $sql;
        }
        foreach ($parts as $i => $part) {
            // odd = the quoted pieces
            $parts[$i] = $i % 2 ? $part : strtolower((string) preg_replace('/\s+/', ' ', $part));
        }

        return trim(implode('', $parts));
    }

    /** @return list<mixed>|null who is asking, as the policies see it now; null = an account the database would not recognise */
    private function scope(Actor $actor): ?array
    {
        if ($actor->userId === null) {
            return [$actor->level, null];
        }
        $user = DB::table('users')->where('id', $actor->userId)->first(['role', 'banned_at']);
        if ($user === null || $user->banned_at !== null) {
            return null;
        }

        return [$actor->level, $actor->userId, $user->role, DB::table('restaurants')->where('user_id', $actor->userId)->orderBy('id')->pluck('id')->all()];
    }

    private static function perimeter(): string
    {
        return self::$perimeter ??= hash('sha256', json_encode([Manifest::views(), Manifest::grants(), Manifest::policies(),
            AllowedFunctions::CATALOG, AllowedFunctions::AGENT, AllowedFunctions::FORBIDDEN_TYPES], JSON_THROW_ON_ERROR));
    }

    private function slot(string $key): string
    {
        return 'agent.sql.'.(hexdec(substr($key, 0, 8)) % self::SLOTS);
    }

    private function seconds(): int
    {
        return (int) config('agent.sql.cache_seconds', 0);
    }
}
