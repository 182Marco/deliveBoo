<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// PostgreSQL only (.claude/plans/PIANO_POSTGRES.md): a no-op on MySQL and SQLite.
//  - the two MySQL-only migrations that turn the prices into DECIMAL (ALTER TABLE ... MODIFY) skip any other database,
//    so on PostgreSQL plates.price would stay a real and orders.price a double precision: here they become numeric,
//    like in production on MySQL (DECIMAL(8,2) and DECIMAL(10,2));
//  - MySQL compares utf8mb4_unicode_ci, so "Mario@x.it" and "mario@x.it" are the same account, order customer and
//    password reset; PostgreSQL does not: the three email columns become citext (unique indexes included).
return new class extends Migration
{
    private const EMAILS = [['users', 'email'], ['password_resets', 'email'], ['orders', 'customer_email']];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE plates ALTER COLUMN price TYPE numeric(8,2) USING round(price::numeric, 2)');
        DB::statement('ALTER TABLE orders ALTER COLUMN price TYPE numeric(10,2) USING round(price::numeric, 2)');

        DB::statement('CREATE EXTENSION IF NOT EXISTS citext');
        foreach (self::EMAILS as [$table, $column]) {
            DB::statement("ALTER TABLE {$table} ALTER COLUMN {$column} TYPE citext");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::EMAILS as [$table, $column]) {
            DB::statement("ALTER TABLE {$table} ALTER COLUMN {$column} TYPE varchar(255)");
        }
        DB::statement('ALTER TABLE plates ALTER COLUMN price TYPE double precision');
        DB::statement('ALTER TABLE orders ALTER COLUMN price TYPE double precision');
    }
};
