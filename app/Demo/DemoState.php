<?php

namespace App\Demo;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Key → JSON store of the demo-data system (table demo_state): install marker and epoch, horizons of
// the generators, last runs. The "lock" row is written only by DemoLock.
final class DemoState
{
    public const TABLE = 'demo_state';

    public static function get(string $key, mixed $default = null): mixed
    {
        $value = DB::table(self::TABLE)->where('key', $key)->value('value');

        return $value === null ? $default : json_decode($value, true);
    }

    public static function put(string $key, mixed $value): void
    {
        $now = now();
        $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $updated = DB::table(self::TABLE)->where('key', $key)->update(['value' => $encoded, 'updated_at' => $now]);
        if ($updated === 0) {
            DB::table(self::TABLE)->insertOrIgnore(['key' => $key, 'value' => $encoded, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public static function forget(string $key): void
    {
        DB::table(self::TABLE)->where('key', $key)->delete();
    }

    /** the table exists (false before the migration): every reader checks it first */
    public static function available(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /** the install marker: null = a database that was never installed nor adopted as a demo */
    public static function install(): ?array
    {
        return self::available() ? self::get('install') : null;
    }
}
