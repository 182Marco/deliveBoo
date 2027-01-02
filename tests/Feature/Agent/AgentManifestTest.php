<?php

namespace Tests\Feature\Agent;

use App\Agent\Schema\Manifest;
use App\Agent\Sql\Actor;
use Illuminate\Support\Facades\DB;

/**
 * The Manifest against the schema `agent` the migrations really built: every declared view and column exists, in the same order, and can be
 * read through the real executor (role foodsy_agent, read-only); every join and every name the Manifest suggests to the model works.
 * The expected columns are read from the SQL of the Manifest itself, so nothing here has to be updated when a view changes.
 *
 * @group pgsql
 */
class AgentManifestTest extends AgentTestCase
{
    /** column => the view and key it points to; the first view the level can read is used */
    private const JOINS = [
        'restaurant_id' => ['restaurants', 'id'],
        'plate_id' => ['plates', 'id'],
        'ingredient_id' => ['ingredients', 'id'],
        'allergen_id' => ['allergens', 'id'],
        'type_id' => ['types', 'id'],
        'dietary_tag_id' => ['dietary_tags', 'id'],
    ];

    /** the same column leads to another view for the own and the business views */
    private const JOINS_BY_PREFIX = [
        'my_' => ['order_id' => ['my_orders', 'id']],
        'biz_' => ['order_id' => ['biz_orders', 'id'], 'promotion_id' => ['biz_promotions', 'id'], 'author_id' => ['biz_accounts', 'id'], 'owner_id' => ['biz_accounts', 'id']],
        'promotion_' => ['promotion_id' => ['promotions', 'id']],
    ];

    /** words of the docs that look like names but are values or tools of the assistant */
    private const NOT_COLUMNS = ['simulate_fees'];

    private function reader(string $level): Actor
    {
        return match ($level) {
            'public' => $this->guest(),
            'own' => $this->actor($this->customerWithOrders()),
            'business' => $this->actor($this->ownerWithOrders()),
            default => $this->actor($this->userWithRole('admin')),
        };
    }

    /** the output columns of a SELECT of the Manifest: split at the commas outside parentheses and quotes, up to the outer FROM */
    private static function declared(string $sql): array
    {
        $items = [''];
        $depth = 0;
        $quoted = false;
        $sql = (string) preg_replace('/^\s*SELECT\s+/i', '', $sql);
        for ($i = 0, $n = strlen($sql); $i < $n; $i++) {
            $c = $sql[$i];
            if ($c === "'") {
                $quoted = ! $quoted;
            } elseif (! $quoted) {
                $depth += ['(' => 1, ')' => -1][$c] ?? 0;
                if ($depth === 0 && preg_match('/\GFROM\s/i', $sql, $m, 0, $i) && ctype_space($sql[$i - 1])) {
                    break;
                }
                if ($depth === 0 && $c === ',') {
                    $items[] = '';

                    continue;
                }
            }
            $items[array_key_last($items)] .= $c;
        }

        return array_map(fn ($item) => preg_match('/(\w+)\s*$/', $item, $m) ? $m[1] : $item, $items);
    }

    /** @return array<string, list<string>> view => columns, from the catalog */
    private function actual(): array
    {
        $out = [];
        foreach (DB::select("SELECT c.relname AS view, a.attname AS col FROM pg_class c JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum > 0 AND NOT a.attisdropped
            WHERE c.relnamespace = 'agent'::regnamespace AND c.relkind = 'v' ORDER BY c.relname, a.attnum") as $r) {
            $out[$r->view][] = $r->col;
        }

        return $out;
    }

    public function test_the_parser_reads_the_columns_of_a_select(): void
    {
        $this->assertSame(['id', 'day', 'state', 'n'],
            self::declared("SELECT a.id, extract(hour FROM a.at)::int AS day, CASE WHEN a.x = 'b, FROM c' THEN 1 END AS state, (SELECT count(*) FROM t) AS n FROM public.a a"));
    }

    public function test_every_declared_view_and_column_exists_and_nothing_else(): void
    {
        $actual = $this->actual();
        $this->assertEqualsCanonicalizing(Manifest::viewNames(), array_keys($actual), 'views of the Manifest and of the schema agent');
        foreach (Manifest::views() as $name => $view) {
            $this->assertSame(self::declared($view['sql']), $actual[$name], "agent.{$name}: the database is behind the Manifest (run the migrations or foodsy:agent:install)");
        }
    }

    public function test_every_declared_column_can_be_read_by_its_level(): void
    {
        foreach (Manifest::views() as $name => $view) {
            $columns = self::declared($view['sql']);
            $result = $this->ask('SELECT '.implode(', ', $columns)." FROM {$name} LIMIT 1", $this->reader($view['level']));
            $this->assertSame($columns, array_column($result->columns, 'name'), $name);
        }
    }

    public function test_every_reference_between_views_can_be_joined(): void
    {
        $views = Manifest::views();
        $joined = 0;
        foreach ($views as $name => $view) {
            foreach (self::declared($view['sql']) as $column) {
                if (! str_ends_with($column, '_id')) {
                    continue;
                }
                $target = self::JOINS[$column] ?? null;
                foreach (self::JOINS_BY_PREFIX as $prefix => $map) {
                    $target ??= str_starts_with($name, $prefix) ? ($map[$column] ?? null) : null;
                }
                $this->assertNotNull($target, "{$name}.{$column}: say in this test which view it joins");
                [$to, $key] = $target;
                // the accounts are for the administrator only, whoever reads the other side
                $level = $views[$to]['level'] === 'admin' ? 'admin' : $view['level'];
                $result = $this->ask("SELECT a.{$column}, b.{$key} FROM {$name} a JOIN {$to} b ON b.{$key} = a.{$column} LIMIT 1", $this->reader($level));
                $this->assertCount(2, $result->columns, "{$name} -> {$to}");
                $joined++;
            }
        }
        $this->assertGreaterThan(30, $joined);
    }

    public function test_the_joins_written_in_the_docs_run(): void
    {
        $found = 0;
        foreach (Manifest::views() as $name => $view) {
            preg_match_all('/\bjoin (\w+) on (\w+)/i', $view['doc'], $m, PREG_SET_ORDER);
            foreach ($m as [, $to, $column]) {
                $key = in_array($column, self::declared(Manifest::views()[$to]['sql']), true) ? $column : 'id';
                $this->ask("SELECT a.{$column} FROM {$name} a JOIN {$to} b ON b.{$key} = a.{$column} LIMIT 1", $this->reader($view['level']));
                $found++;
            }
        }
        $this->assertGreaterThan(0, $found, 'the docs still suggest at least one join');
    }

    public function test_the_docs_name_only_views_columns_and_values_that_exist(): void
    {
        $known = array_fill_keys(self::NOT_COLUMNS, true);
        foreach ($this->actual() as $name => $columns) {
            $known += array_fill_keys([$name, ...$columns], true);
        }
        // values (amount_off, in_progress...) are literals of the code that defines them
        $values = implode("\n", array_column(Manifest::views(), 'sql')).file_get_contents(app_path('Promotion.php')).file_get_contents(app_path('Platform/FeeSchedule.php'));
        $unknown = [];
        foreach (Manifest::views() as $name => $view) {
            preg_match_all('/\b[a-z]+(?:_[a-z]+)+\b(?!\*)/', $view['doc'], $m);
            foreach (array_unique($m[0]) as $word) {
                if (! isset($known[$word]) && ! str_contains($values, "'{$word}'")) {
                    $unknown[] = "{$name}: {$word}";
                }
            }
        }
        $this->assertSame([], $unknown);
    }
}
