<?php

namespace App\Agent\Sql;

/**
 * Decides, from what PostgreSQL itself understood of a statement, whether the agent may run it.
 *
 * The statement is analysed by the server (SqlExecutor creates a temporary view from it, in a transaction it rolls back,
 * and reads the dependencies the server recorded: pg_depend). So the checks apply to the REAL objects the statement uses,
 * after name resolution: quoting, search_path, schema qualification or case tricks cannot hide a relation or a function.
 * It is the same parser and analyser that will later run the statement: no second parser that could disagree with it.
 * This is a layer for clear errors and for the functions the privileges cannot take away; the privileges, the read-only
 * transaction and the row-level security hold even if this check is skipped (tests prove it).
 *
 * @phpstan-type Dep array{cls: string, obj: int, sub: int, name: ?string, volatile: ?string, kind: ?string}
 */
final class SqlGuard
{
    /** @param list<object> $deps rows of the dependency query (see SqlExecutor::DEPENDENCIES_SQL) */
    public function check(array $deps, Actor $actor): void
    {
        $views = $this->visibleViews($actor);
        foreach ($deps as $d) {
            match ($d->cls) {
                'pg_class' => $this->relation($d, $views),
                'pg_proc' => $this->routine($d),
                'pg_proc_vol' => $this->volatility($d),
                'svf' => $this->valueFunction($d),
                'pg_operator' => $this->operator($d),
                'pg_type' => $this->type($d),
                default => throw new SqlRejected('object', 'The statement uses an object that is not available.'),
            };
        }
    }

    /** @return array<string, true> */
    private function visibleViews(Actor $actor): array
    {
        $visible = [];
        foreach (\App\Agent\Schema\Manifest::views() as $name => $view) {
            if (in_array($view['level'], $actor->viewLevels(), true)) {
                $visible["agent.{$name}"] = true;
            }
        }

        return $visible;
    }

    private function relation(object $d, array $views): void
    {
        if ($d->self) {
            return;
        }
        if (! isset($views[$d->name])) {
            throw new SqlRejected('relation', $d->name !== null && str_starts_with($d->name, 'agent.')
                ? "The view {$d->name} is not available for this user."
                : 'Only the views of the schema agent can be queried'.($d->name ? " (not {$d->name})" : '').'.');
        }
    }

    private function routine(object $d): void
    {
        [$schema, $name] = explode('.', (string) $d->name, 2) + [null, null];
        if ($schema === 'agent' && in_array($name, AllowedFunctions::AGENT, true)) {
            return;
        }
        if ($schema === 'pg_catalog' && in_array($name, AllowedFunctions::CATALOG, true) && $d->volatile !== 'v') {
            return;
        }
        throw new SqlRejected('function', "The function {$d->name} is not allowed. Use plain columns and aggregates (sum, count, avg, round, string_agg, jsonb_agg, jsonb_build_object, row_to_json are fine).");
    }

    // the function behind an operator (textlike behind LIKE): the operator is vetted as a class, but nothing volatile may hide behind it
    private function volatility(object $d): void
    {
        if ($d->volatile === 'v') {
            throw new SqlRejected('function', "The operator function {$d->name} is not allowed.");
        }
    }

    // CURRENT_DATE, CURRENT_TIME, CURRENT_TIMESTAMP, LOCALTIME, LOCALTIMESTAMP (ops 0-8) tell the time; the others tell who is connected
    private function valueFunction(object $d): void
    {
        if ($d->oid > 8) {
            throw new SqlRejected('function', 'That value function is not allowed.');
        }
    }

    private function operator(object $d): void
    {
        if (! str_starts_with((string) $d->name, 'pg_catalog.')) {
            throw new SqlRejected('operator', "The operator {$d->name} is not allowed.");
        }
    }

    private function type(object $d): void
    {
        [$schema, $name] = explode('.', (string) $d->name, 2) + [null, null];
        if ($schema !== 'pg_catalog' || in_array($name, AllowedFunctions::FORBIDDEN_TYPES, true)) {
            throw new SqlRejected('type', "The type {$d->name} is not allowed.");
        }
    }
}
