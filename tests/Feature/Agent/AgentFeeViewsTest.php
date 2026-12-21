<?php

namespace Tests\Feature\Agent;

use App\User;
use Illuminate\Support\Facades\DB;

/**
 * The fee configuration the agent can read (.claude/plans/PIANO_FEE_PIATTAFORMA.md, step 10): the admin sees it, nobody else gets
 * a row, and the agent can never change it (the agent role only has SELECT on the views; the tables behind are out of its reach).
 *
 * @group pgsql
 */
class AgentFeeViewsTest extends AgentTestCase
{
    private function admin(): User
    {
        return User::where('email', config('demo.accounts.admin.email'))->firstOrFail();
    }

    public function test_the_admin_reads_the_fee_configuration_exactly_as_stored(): void
    {
        $admin = $this->actor($this->admin());
        $this->assertSame(DB::table('platform_fee_tiers')->count(), $this->rows('SELECT * FROM admin_fee_tiers', $admin));
        $this->assertSame(DB::table('platform_fee_settings')->value('model'), $this->scalar('SELECT model FROM admin_fee_settings', $admin));
        $this->assertSame(1, $this->rows('SELECT * FROM admin_fee_settings', $admin));
    }

    public function test_nobody_else_sees_a_row_even_without_the_guard(): void
    {
        $ctx = fn (\App\Agent\Sql\Actor $a) => (new \App\Agent\Sql\ContextSigner)->token($a->userId);
        foreach (['admin_fee_tiers', 'admin_fee_settings'] as $view) {
            $this->assertSame('0', (string) $this->raw("SELECT count(*) AS n FROM agent.{$view}")[0]['n'], "guest sees {$view}");
            foreach ([$this->customerWithOrders(), $this->ownerWithOrders()] as $user) {
                $this->assertSame('0', (string) $this->raw("SELECT count(*) AS n FROM agent.{$view}", $ctx($this->actor($user)))[0]['n'], "{$user->role} sees {$view}");
            }
        }
    }

    public function test_the_agent_cannot_change_the_fees_with_or_without_the_guard(): void
    {
        $admin = $this->actor($this->admin());
        $before = [DB::table('platform_fee_settings')->first(), DB::table('platform_fee_tiers')->count()];
        foreach (["UPDATE admin_fee_settings SET model = 'fixed'", "DELETE FROM admin_fee_tiers", "INSERT INTO admin_fee_tiers (kind) VALUES ('fixed')",
            "UPDATE platform_fee_settings SET model = 'fixed'", 'TRUNCATE platform_fee_tiers'] as $sql) {
            try {
                $this->ask($sql, $admin);
                $this->fail("must be rejected: {$sql}");
            } catch (\App\Agent\Sql\SqlRejected) {
                $this->addToAssertionCount(1);
            }
        }
        // even the raw connection (no parser) has no privilege to write
        foreach (["UPDATE agent.admin_fee_settings SET model = 'fixed'", 'DELETE FROM agent.admin_fee_tiers', "UPDATE public.platform_fee_settings SET model = 'fixed'"] as $sql) {
            try {
                $this->raw($sql, (new \App\Agent\Sql\ContextSigner)->token($admin->userId), false);
                $this->fail("the database must refuse: {$sql}");
            } catch (\Throwable $e) {
                $this->assertStringNotContainsString('must refuse', $e->getMessage());
            }
        }
        $this->assertEquals($before, [DB::table('platform_fee_settings')->first(), DB::table('platform_fee_tiers')->count()]);
    }

    public function test_only_the_admin_has_the_fee_views_in_the_prompt(): void
    {
        $this->assertStringContainsString('admin_fee_settings', \App\Agent\Prompt\SchemaDoc::for($this->actor($this->admin())));
        $this->assertStringNotContainsString('admin_fee_settings', \App\Agent\Prompt\SchemaDoc::for($this->actor($this->ownerWithOrders())));
        $this->assertStringNotContainsString('admin_fee_settings', \App\Agent\Prompt\SchemaDoc::for($this->guest()));
    }
}
