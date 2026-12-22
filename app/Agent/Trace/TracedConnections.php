<?php

namespace App\Agent\Trace;

use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\SQLiteConnection;

/** Gives the SqlTrace the number of rows a SELECT of the application returned (the query event does not carry it). Behaviour is otherwise untouched. */
trait CountsRows
{
    public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
    {
        $before = SqlTrace::count();
        $rows = parent::select($query, $bindings, $useReadPdo, $fetchUsing);
        SqlTrace::rowsSince($before, count($rows));

        return $rows;
    }

    public function cursor($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
    {
        $before = SqlTrace::count();
        $generator = parent::cursor($query, $bindings, $useReadPdo, $fetchUsing);

        return (function () use ($generator, $before) {
            $n = 0;
            foreach ($generator as $key => $row) {
                $n++;
                yield $key => $row;
            }
            SqlTrace::rowsSince($before, $n);
        })();
    }
}

final class TracedPostgresConnection extends PostgresConnection
{
    use CountsRows;
}

final class TracedMySqlConnection extends MySqlConnection
{
    use CountsRows;
}

final class TracedSQLiteConnection extends SQLiteConnection
{
    use CountsRows;
}

final class TracedConnections
{
    public static function register(): void
    {
        Connection::resolverFor('pgsql', fn ($pdo, $db, $prefix, $config) => new TracedPostgresConnection($pdo, $db, $prefix, $config));
        Connection::resolverFor('mysql', fn ($pdo, $db, $prefix, $config) => new TracedMySqlConnection($pdo, $db, $prefix, $config));
        Connection::resolverFor('sqlite', fn ($pdo, $db, $prefix, $config) => new TracedSQLiteConnection($pdo, $db, $prefix, $config));
    }
}
