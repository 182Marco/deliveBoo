<?php

namespace App\Console\Commands;

use App\Database\Copier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

// MySQL -> PostgreSQL migration and its rollback (.claude/plans/PIANO_POSTGRES.md). The two ends are the connections
// copy_mysql and copy_pgsql (COPY_* variables), whatever DB_CONNECTION says; the schema of the target must already exist
// (`php artisan migrate --database=copy_pgsql --force`). The source is never written. Exit 0 only if the copy (when asked)
// and the verification both succeeded.
class DatabaseCopy extends Command
{
    protected $signature = 'foodsy:db:copy
        {--from=copy_mysql : connection to read}
        {--to=copy_pgsql : connection to write}
        {--tables= : comma separated tables (default: all)}
        {--chunk=5000 : rows per insert}
        {--truncate-target : empty the target tables first; needs --confirm-database with the target database name}
        {--confirm-database= : the name of the target database, to confirm --truncate-target}
        {--overwrite-fees : replace the admin's platform fee configuration already stored in the target (refused otherwise)}
        {--verify-only : copy nothing, only compare the two databases}
        {--no-verify : skip the comparison after the copy}
        {--dry-run : check that the copy can start and list the tables}';

    protected $description = 'Copy every table from one Foodsy database to another (MySQL <-> PostgreSQL) and verify it row by row';

    public function handle(): int
    {
        $from = (string) $this->option('from');
        $to = (string) $this->option('to');
        $log = fn (string $line) => $this->line($line);
        $copier = (new Copier($from, $to, $log, (int) $this->option('chunk')))->overwriteFees((bool) $this->option('overwrite-fees'));
        $only = $this->option('tables') ? array_map('trim', explode(',', (string) $this->option('tables'))) : null;
        $tables = $copier->tables($only);
        $this->info(sprintf('%s (%s) -> %s (%s): %d tables', $from, DB::connection($from)->getDatabaseName(), $to, DB::connection($to)->getDatabaseName(), count($tables)));

        $truncate = (bool) $this->option('truncate-target');
        if ($truncate && $this->option('confirm-database') !== DB::connection($to)->getDatabaseName()) {
            $this->error('--truncate-target needs --confirm-database=<name of the target database>.');

            return self::FAILURE;
        }

        if (! $this->option('verify-only')) {
            if ($problems = $copier->preflight($tables, $truncate)) {
                foreach ($problems as $p) {
                    $this->error($p);
                }

                return self::FAILURE;
            }
            if ($this->option('dry-run')) {
                $this->info('Dry run: the copy can start. Tables: '.implode(', ', $tables));

                return self::SUCCESS;
            }
            $started = microtime(true);
            if (! $this->option('no-verify')) {
                // one snapshot of the source for the copy and the comparison: also exact on a database that is being written
                $done = $copier->copyAndVerify($tables, $truncate);
                $this->info(sprintf('Copied %d rows and compared them in %.1f s.', array_sum($done['rows']), microtime(true) - $started));
                foreach ($done['report'] as $line) {
                    $this->line($line);
                }
                $done['ok'] ? $this->info('Verification passed: counts, digests, sums and sequences.') : $this->error('Verification FAILED.');

                return $done['ok'] ? self::SUCCESS : self::FAILURE;
            }
            $rows = $copier->copy($tables, $truncate);
            $this->info(sprintf('Copied %d rows in %.1f s.', array_sum($rows), microtime(true) - $started));
        }

        if ($this->option('no-verify')) {
            return self::SUCCESS;
        }
        $started = microtime(true);
        $result = $copier->verify($tables);
        foreach ($result['report'] as $line) {
            $this->line($line);
        }
        $result['ok'] ? $this->info(sprintf('Verification passed in %.1f s: counts, digests, sums and sequences.', microtime(true) - $started))
            : $this->error('Verification FAILED.');

        return $result['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
