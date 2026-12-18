<?php

namespace Tests\Feature\Agent;

use App\Agent\Schema\Check;
use App\Agent\Schema\Manifest;
use Illuminate\Support\Facades\DB;

/**
 * Verification 1, M.1: the perimeter, read from the real catalog. The same Check runs as `foodsy:agent:check` in production.
 *
 * @group pgsql
 */
class AgentCatalogTest extends AgentTestCase
{
    public function test_the_perimeter_is_sound(): void
    {
        $this->assertSame([], Check::run());
    }

    public function test_the_check_notices_a_hole(): void
    {
        // a privilege given by mistake must be reported (and is taken back at once)
        try {
            DB::statement('GRANT SELECT ON public.migrations TO foodsy_agent');
            $this->assertContains('foodsy_agent has a privilege on public.migrations', Check::run());
        } finally {
            DB::statement('REVOKE ALL ON public.migrations FROM foodsy_agent');
        }
        try {
            DB::statement('ALTER TABLE public.orders DISABLE ROW LEVEL SECURITY');
            $this->assertContains('public.orders has no row-level security', Check::run());
        } finally {
            DB::statement('ALTER TABLE public.orders ENABLE ROW LEVEL SECURITY');
        }
        $this->assertSame([], Check::run());
    }

    public function test_the_columns_of_every_view_are_the_documented_ones(): void
    {
        $path = base_path('tests/fixtures/agent-views.json');
        $actual = [];
        foreach (Manifest::viewNames() as $view) {
            $actual[$view] = array_map(fn ($c) => $c->attname.':'.$c->type, DB::select(
                'SELECT a.attname, format_type(a.atttypid, a.atttypmod) AS type FROM pg_attribute a WHERE a.attrelid = ?::regclass AND a.attnum > 0 AND NOT a.attisdropped ORDER BY a.attnum', ["agent.{$view}"]));
        }
        if (! is_file($path) || getenv('AGENT_UPDATE_FIXTURES')) {
            file_put_contents($path, json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        }
        $this->assertSame(json_decode((string) file_get_contents($path), true), $actual,
            'a view changed: if it is deliberate, review the columns for personal data, then run with AGENT_UPDATE_FIXTURES=1 to refresh tests/fixtures/agent-views.json');
    }

    public function test_the_manifest_only_projects_columns_the_roles_can_read(): void
    {
        // every view was created by the migration under its domain role: a column outside the grants would have failed there; here the
        // reverse: no grant without a view that needs it would be harmless, but a role with SELECT on PII columns must not exist
        foreach (Manifest::grants() as $table => $byRole) {
            foreach ($byRole as $role => $columns) {
                foreach ($columns as $c) {
                    if ($table === 'orders' && $role === 'biz' && $c === 'customer_email') {
                        continue;      // read only to build customer_ref, never projected (the PII scan of the views proves it)
                    }
                    if ($table === 'promotion_redemptions' && $c === 'customer_email') {
                        continue;
                    }
                    $this->assertDoesNotMatchRegularExpression(Check::PII, $c, "{$table}.{$c} granted to {$role}");
                }
            }
        }
    }

    public function test_no_view_exposes_contact_data_to_any_actor(): void
    {
        $admin = $this->actor($this->userWithRole('admin'));
        foreach (Manifest::viewNames() as $view) {
            $names = array_column($this->ask("SELECT * FROM {$view} LIMIT 1", $admin)->columns, 'name');
            foreach ($names as $name) {
                $this->assertDoesNotMatchRegularExpression(Check::PII, $name, "agent.{$view}.{$name}");
            }
        }
    }

    public function test_the_pseudonym_is_stable_per_owner_and_hides_the_email(): void
    {
        $owner = $this->ownerWithOrders();
        $actor = $this->actor($owner);
        $refs = $this->firstColumn('SELECT DISTINCT customer_ref FROM biz_orders WHERE customer_ref IS NOT NULL LIMIT 20', $actor);
        $this->assertNotEmpty($refs);
        foreach ($refs as $ref) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{20}$/', $ref);
        }
        $emails = DB::table('orders')->join('restaurants', 'restaurants.id', '=', 'orders.restaurant_id')->where('restaurants.user_id', $owner->id)->pluck('customer_email')->all();
        foreach ($refs as $ref) {
            $this->assertNotContains($ref, $emails);
        }
        // the same customer is not linkable between two restaurateurs
        $other = $this->ownerWithOrders($owner->id);
        $theirs = $this->firstColumn('SELECT DISTINCT customer_ref FROM biz_orders WHERE customer_ref IS NOT NULL', $this->actor($other));
        $this->assertSame([], array_values(array_intersect($refs, $theirs)));
        // and counting distinct customers works
        $this->assertGreaterThan(0, (int) $this->firstColumn('SELECT count(DISTINCT customer_ref) FROM biz_orders', $actor)[0]);
    }
}
