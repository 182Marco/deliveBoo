<?php

namespace App\Demo;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Decides whether a demo command may write (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §9.7 and §9.15).
// Layers: 1) switch DEMO_DATA_REFRESH; 2) marker "install" in demo_state; 3) with APP_ENV=production
// also DEMO_INSTANCE=true. Every writing command asks denial() first and stops on a reason.
//
//   state            how it is recognised                       allowed
//   schema_pending   migrations not all run                     nothing (deploy migrates)
//   empty            no users and no orders, no marker          install
//   installing       marker with status "installing"            install (resumes)
//   installed        marker with status "installed"             refresh / maintain / visitors
//   unmarked         users or orders, no marker                 adopt, only outside production
final class DemoGuard
{
    public const SCHEMA_PENDING = 'schema_pending';
    public const EMPTY = 'empty';
    public const INSTALLING = 'installing';
    public const INSTALLED = 'installed';
    public const UNMARKED = 'unmarked';

    public const INSTALL = 'install';
    public const ADOPT = 'adopt';
    public const REFRESH = 'refresh';
    public const VISITORS = 'visitors';

    public static function state(): string
    {
        if (self::pendingMigrations() !== []) {
            return self::SCHEMA_PENDING;
        }

        $status = DemoState::install()['status'] ?? null;
        if ($status === self::INSTALLED || $status === self::INSTALLING) {
            return $status;
        }

        return DB::table('users')->exists() || DB::table('orders')->exists() ? self::UNMARKED : self::EMPTY;
    }

    /** migrations of the code not yet run on this database (all of them before the first migrate) */
    public static function pendingMigrations(): array
    {
        $migrator = app('migrator');
        $files = $migrator->getMigrationFiles(array_merge([database_path('migrations')], $migrator->paths()));
        if (! $migrator->repositoryExists()) {
            return array_keys($files);
        }

        return array_values(array_diff(array_keys($files), $migrator->getRepository()->getRan()));
    }

    /** why $action is refused on this database and configuration, null when it is allowed */
    public static function denial(string $action): ?string
    {
        if (! config('demo_data.refresh')) {
            return 'Demo data is switched off (DEMO_DATA_REFRESH=false).';
        }
        if (app()->environment('production') && ($action === self::ADOPT || ! config('demo_data.instance'))) {
            return $action === self::ADOPT
                ? 'Adopting an existing database is never allowed in production.'
                : 'Production database that is not declared a demo (DEMO_INSTANCE=false).';
        }

        $state = self::state();
        if ($state === self::SCHEMA_PENDING) {
            return 'Migrations pending: run "php artisan migrate" first.';
        }

        return match ($action) {
            self::INSTALL => match ($state) {
                self::EMPTY, self::INSTALLING => null,
                self::INSTALLED => 'The demo is already installed.',
                default => 'The database already holds data without the demo marker: install refused.',
            },
            self::ADOPT => match ($state) {
                self::UNMARKED => null,
                self::INSTALLED => 'The demo is already installed or adopted.',
                self::EMPTY => 'Empty database: use foodsy:demo:install.',
                default => 'An install is in progress: resume it with foodsy:demo:install.',
            },
            self::REFRESH => $state === self::INSTALLED ? null : 'The database is not an installed demo.',
            self::VISITORS => match (true) {
                $state !== self::INSTALLED => 'The database is not an installed demo.',
                ! config('demo_data.instance') => 'Visitor cleanup runs only on a demo instance (DEMO_INSTANCE=true).',
                ! config('demo_data.visitor_cleanup') => 'Visitor cleanup is switched off (DEMO_VISITOR_CLEANUP=false).',
                default => null,
            },
            default => "Unknown demo action \"$action\".",
        };
    }

    public static function allows(string $action): bool
    {
        return self::denial($action) === null;
    }

    /** a table of the schema has the demo_key column (false before the migration) */
    public static function marks(string $table): bool
    {
        return Schema::hasColumn($table, 'demo_key');
    }
}
