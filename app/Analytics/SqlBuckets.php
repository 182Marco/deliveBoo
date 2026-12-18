<?php

namespace App\Analytics;

use Illuminate\Support\Facades\DB;

/**
 * Date and time expressions for the aggregations of the backoffice, for the databases of the
 * project: MySQL (development, production), PostgreSQL (migration in progress) and SQLite (tests). Only fixed SQL is returned: the
 * column is always one of ours, never user input.
 */
final class SqlBuckets
{
    private static function sqlite(): bool
    {
        return DB::connection()->getDriverName() === 'sqlite';
    }

    private static function pgsql(): bool
    {
        return DB::connection()->getDriverName() === 'pgsql';
    }

    /** 'day' → 2026-03-14, 'week' → the Monday of the week, 'month' → 2026-03 */
    public static function period(string $granularity, string $column): string
    {
        return match ([$granularity, self::sqlite(), self::pgsql()]) {
            ['day', true, false] => "strftime('%Y-%m-%d', {$column})",
            ['day', false, true] => "to_char({$column}, 'YYYY-MM-DD')",
            ['day', false, false] => "DATE_FORMAT({$column}, '%Y-%m-%d')",
            ['week', true, false] => "date({$column}, '-' || ((CAST(strftime('%w', {$column}) AS INTEGER) + 6) % 7) || ' days')",
            // date_trunc('week') is the Monday (ISO), like the other two
            ['week', false, true] => "to_char(date_trunc('week', {$column}), 'YYYY-MM-DD')",
            ['week', false, false] => "DATE_FORMAT(DATE_SUB({$column}, INTERVAL WEEKDAY({$column}) DAY), '%Y-%m-%d')",
            ['month', true, false] => "strftime('%Y-%m', {$column})",
            ['month', false, true] => "to_char({$column}, 'YYYY-MM')",
            ['month', false, false] => "DATE_FORMAT({$column}, '%Y-%m')",
            default => throw new \InvalidArgumentException("Unknown granularity {$granularity}"),
        };
    }

    /** 0 = Monday … 6 = Sunday */
    public static function weekday(string $column): string
    {
        return match (true) {
            self::sqlite() => "((CAST(strftime('%w', {$column}) AS INTEGER) + 6) % 7)",
            self::pgsql() => "(CAST(extract(isodow from {$column}) AS INTEGER) - 1)",
            default => "WEEKDAY({$column})",
        };
    }

    /** 0 … 23 */
    public static function hour(string $column): string
    {
        return match (true) {
            self::sqlite() => "CAST(strftime('%H', {$column}) AS INTEGER)",
            self::pgsql() => "CAST(extract(hour from {$column}) AS INTEGER)",
            default => "HOUR({$column})",
        };
    }

    /** minutes between two timestamps (whole minutes: MySQL truncates, PostgreSQL floors, SQLite rounds) */
    public static function minutesBetween(string $from, string $to): string
    {
        return match (true) {
            self::sqlite() => "CAST(ROUND((julianday({$to}) - julianday({$from})) * 1440) AS INTEGER)",
            self::pgsql() => "CAST(floor(extract(epoch from ({$to} - {$from})) / 60) AS INTEGER)",
            default => "TIMESTAMPDIFF(MINUTE, {$from}, {$to})",
        };
    }

    /** the granularity that keeps a chart readable: days up to 2 months, weeks up to ~6 months, then months */
    public static function granularityFor(Period $period): string
    {
        return match (true) {
            $period->days() <= 62 => 'day',
            $period->days() <= 190 => 'week',
            default => 'month',
        };
    }
}
