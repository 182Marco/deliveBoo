<?php

namespace App\Demo;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

// The only door through which the demo-data system updates or deletes rows (§9.3): every query starts
// with whereNotNull('demo_key'), so a row written by a person (demo_key null) can never be touched.
// Never truncate, migrate:fresh, db:wipe or a delete without this class (tests/Feature/Demo/DemoRowsTest).
final class DemoRows
{
    // tables with the demo_key column (migration add_demo_key_to_demo_tables)
    public const TABLES = ['users', 'restaurants', 'plates', 'orders', 'reviews'];

    // the campaign tables (promotions and their redemptions) have a demo_key too, but stay out of TABLES: the seeders,
    // the adoption and the visitor cleanup do not write them, only App\Demo\Campaigns does
    public const CAMPAIGN_TABLES = ['promotions', 'promotion_redemptions'];

    // rows of the original 2021 project (OrdersTableSeeder): marked, never pruned
    public const LEGACY_PREFIX = 'legacy:';

    /** the demo rows of a table, optionally narrowed by $scope(Builder) */
    public static function query(string $table, ?Closure $scope = null): Builder
    {
        if (! in_array($table, [...self::TABLES, ...self::CAMPAIGN_TABLES], true)) {
            throw new InvalidArgumentException("Table \"$table\" has no demo_key column.");
        }

        $query = DB::table($table)->whereNotNull($table.'.demo_key');
        if ($scope) {
            $scope($query);
        }

        return $query;
    }

    public static function update(string $table, Closure $scope, array $values): int
    {
        return self::query($table, $scope)->update($values);
    }

    public static function delete(string $table, Closure $scope): int
    {
        return self::query($table, $scope)->delete();
    }

    /** demo rows created before $before that may be pruned: legacy rows are excluded */
    public static function prunable(string $table, CarbonInterface $before, string $column = 'created_at'): Builder
    {
        return self::query($table, fn (Builder $q) => $q
            ->where($table.'.'.$column, '<', $before->copy()->utc()->toDateTimeString())
            ->where($table.'.demo_key', 'not like', self::LEGACY_PREFIX.'%'));
    }

    /** delete the rows of a child table (e.g. order_plate) that belong to demo rows of $parent */
    public static function deleteChildren(string $child, string $foreignKey, string $parent, Closure $parentScope): int
    {
        $parents = self::query($parent, $parentScope)->select($parent.'.id');

        return DB::table($child)->whereIn($foreignKey, $parents)->delete();
    }
}
