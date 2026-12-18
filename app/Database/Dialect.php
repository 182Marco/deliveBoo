<?php

namespace App\Database;

use Illuminate\Support\Facades\DB;

/**
 * The few places where the SQL of the project depends on the database: MySQL (production, development),
 * PostgreSQL (migration in progress, .claude/plans/PIANO_POSTGRES.md) and SQLite (tests). Everything else is
 * portable SQL written through the query builder.
 */
final class Dialect
{
    public static function driver(): string
    {
        return DB::connection()->getDriverName();
    }

    public static function isPostgres(): bool
    {
        return self::driver() === 'pgsql';
    }

    public static function isMysql(): bool
    {
        return in_array(self::driver(), ['mysql', 'mariadb'], true);
    }

    /**
     * A column quoted for raw SQL, the way the query builder does it: o.customer_lastName is a mixed-case name that
     * PostgreSQL folds to lowercase when it is not quoted ("o"."customer_lastName"), MySQL uses backticks.
     */
    public static function column(string $column): string
    {
        return DB::connection()->getQueryGrammar()->wrap($column);
    }

    /**
     * An expression as text, to mix it with a string in COALESCE or a comparison (MySQL converts by itself, PostgreSQL
     * refuses bigint with varchar; CAST AS CHAR would cut to one character on PostgreSQL).
     */
    public static function text(string $expression): string
    {
        return self::isMysql() ? "CAST({$expression} AS CHAR)" : "CAST({$expression} AS TEXT)";
    }

    /**
     * The LIKE of the searches typed by a person: MySQL (utf8mb4_unicode_ci) and SQLite ignore the case, PostgreSQL
     * only does with ILIKE. Not for the prefixes of the demo keys, which are exact.
     */
    public static function like(): string
    {
        return self::isPostgres() ? 'ilike' : 'like';
    }
}
