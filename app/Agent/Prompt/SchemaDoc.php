<?php

namespace App\Agent\Prompt;

use App\Agent\Schema\Manifest;
use App\Agent\Sql\Actor;
use Illuminate\Support\Facades\DB;

/** The documentation of the views the actor may query, generated from the manifest and the REAL columns (never written by hand, so it cannot drift). */
final class SchemaDoc
{
    /** @var array<string, list<string>>|null */
    private static ?array $columns = null;

    public static function for(Actor $actor): string
    {
        $columns = self::columns();
        $out = [];
        foreach (Manifest::views() as $name => $view) {
            if (! in_array($view['level'], $actor->viewLevels(), true)) {
                continue;
            }
            $out[] = "{$name}({$columns[$name][0]})\n  ".$view['doc'];
        }

        return implode("\n", $out);
    }

    /** @return array<string, list<string>> view => [one string "col type, col type, ..."] */
    private static function columns(): array
    {
        if (self::$columns !== null) {
            return self::$columns;
        }
        $rows = DB::select("SELECT c.relname AS view, a.attname AS col, format_type(a.atttypid, a.atttypmod) AS type FROM pg_attribute a JOIN pg_class c ON c.oid = a.attrelid JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'agent' AND c.relkind = 'v' AND a.attnum > 0 AND NOT a.attisdropped ORDER BY c.relname, a.attnum");
        $by = [];
        foreach ($rows as $r) {
            $type = preg_replace(['/character varying(\(\d+\))?/', '/timestamp without time zone/', '/timestamp with time zone/', '/double precision/'], ['text', 'timestamp', 'timestamptz', 'float'], $r->type);
            $by[$r->view][] = "{$r->col} {$type}";
        }

        return self::$columns = array_map(fn ($c) => [implode(', ', $c)], $by);
    }

    public static function forget(): void
    {
        self::$columns = null;
    }
}
