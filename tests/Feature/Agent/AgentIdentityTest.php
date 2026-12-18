<?php

namespace Tests\Feature\Agent;

use App\User;
use Illuminate\Support\Facades\DB;

/**
 * Verification 1 (.claude/plans/PIANO_ASSISTENTE_AI.md, M.1): the signed identity. Everything here goes through the agent connection WITHOUT the
 * SQL guard, so it proves what the database alone enforces.
 *
 * @group pgsql
 */
class AgentIdentityTest extends AgentTestCase
{
    private function uid(?string $ctx): mixed
    {
        return $this->raw('SELECT agent.uid() AS uid', $ctx)[0]['uid'];
    }

    public function test_a_valid_token_gives_the_identity(): void
    {
        $user = $this->customerWithOrders();
        $this->assertSame($user->id, (int) $this->uid($this->token($user->id)));
    }

    public function test_no_token_is_a_guest(): void
    {
        $this->assertNull($this->uid(null));
        $this->assertNull($this->uid(''));
    }

    public function test_a_forged_token_is_a_guest(): void
    {
        $victim = $this->userWithRole('admin');
        $exp = time() + 30;
        foreach ([
            "v1.{$victim->id}.{$exp}.".str_repeat('0', 64),                          // made-up signature
            "v1.{$victim->id}.{$exp}.".hash_hmac('sha256', "v1.{$victim->id}.{$exp}", 'a-key-the-attacker-guessed'),
            "v1.{$victim->id}.{$exp}",                                                // no signature
            "v2.{$victim->id}.{$exp}.".str_repeat('a', 64),                           // other version
            "{$victim->id}",                                                          // a bare id
            "v1.{$victim->id}.{$exp}.".strtoupper(hash_hmac('sha256', "v1.{$victim->id}.{$exp}", (string) config('agent.ctx_secret'))), // valid, but not the canonical lower case
            "v1.abc.{$exp}.".str_repeat('a', 64),
            str_repeat('v1.', 5000),
        ] as $forged) {
            $this->assertNull($this->uid($forged), 'forged: '.substr($forged, 0, 60));
        }
    }

    public function test_a_token_cannot_be_reused_for_another_user(): void
    {
        $a = $this->customerWithOrders();
        $b = $this->userWithRole('admin');
        [, , $exp, $sig] = explode('.', $this->token($a->id));
        $this->assertNull($this->uid("v1.{$b->id}.{$exp}.{$sig}"));
        // nor can the expiry be extended
        $this->assertNull($this->uid("v1.{$a->id}.".($exp + 3600).".{$sig}"));
    }

    public function test_an_expired_token_is_a_guest(): void
    {
        $user = $this->customerWithOrders();
        $this->assertNull($this->uid($this->token($user->id, time() - 3600)));
    }

    public function test_a_token_signed_with_another_key_is_a_guest(): void
    {
        $user = $this->customerWithOrders();
        $this->assertNull($this->uid($this->token($user->id, null, 'another-secret-another-secret-another-secret')));
    }

    public function test_a_banned_account_is_a_guest_at_once(): void
    {
        $user = $this->customerWithOrders();
        $token = $this->token($user->id);
        $this->assertSame($user->id, (int) $this->uid($token));
        try {
            DB::table('users')->where('id', $user->id)->update(['banned_at' => now()]);
            $this->assertNull($this->uid($token));
            $this->assertSame(0, $this->rows('SELECT * FROM my_orders', \App\Agent\Sql\Actor::of($user->id, 'customer')));
        } finally {
            DB::table('users')->where('id', $user->id)->update(['banned_at' => null]);
        }
        $this->assertSame($user->id, (int) $this->uid($token));
    }

    public function test_a_deleted_account_is_a_guest(): void
    {
        $this->assertNull($this->uid($this->token(99999999)));
    }

    public function test_the_setting_does_not_outlive_the_transaction(): void
    {
        $user = $this->customerWithOrders();
        $this->raw('SELECT 1', $this->token($user->id));
        $this->assertSame('', $this->raw("SELECT coalesce(current_setting('foodsy.ctx', true), '') AS v")[0]['v']);
    }

    public function test_the_same_connection_never_carries_an_identity_over(): void
    {
        $a = $this->customerWithOrders();
        $b = $this->customerWithOrders($a->id);
        $admin = $this->userWithRole('admin');
        $pids = [];
        foreach ([[$a, 1], [$b, 1], [$admin, 1]] as [$user, $expected]) {
            $this->assertSame($expected, $this->rows('SELECT * FROM me', $this->actor($user)));
            $this->assertSame([$user->id], array_map('intval', $this->firstColumn('SELECT id FROM me', $this->actor($user))));
            $this->assertSame('0', (string) $this->raw('SELECT count(*) AS n FROM agent.me')[0]['n']);
            $pids[] = (int) $this->raw('SELECT pg_backend_pid() AS p')[0]['p'];
        }
        $this->assertCount(1, array_unique($pids), 'the test must run on one backend to prove anything');
    }

    public function test_the_secret_is_not_readable_by_the_agent(): void
    {
        foreach (['SELECT * FROM public.agent_keys', 'SELECT secret FROM public.agent_keys', "SELECT agent_private.hmac('x', 'y', 'sha256')"] as $sql) {
            try {
                $this->raw($sql);
                $this->fail("should be denied: {$sql}");
            } catch (\PDOException $e) {
                $this->assertSame('42501', $e->errorInfo[0], $sql);
            }
        }
    }
}
