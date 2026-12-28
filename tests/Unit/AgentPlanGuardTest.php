<?php

namespace Tests\Unit;

use App\Agent\Sql\PlanGuard;
use App\Agent\Sql\SqlRejected;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The checks on a restaurateur's statement, on plans recorded from PostgreSQL 16 (tests/fixtures/agent-partner-plans.json,
 * an owner with 33 restaurants and 174k orders): no database needed, so it runs with SQLite too. AgentPartnerGuardTest
 * checks the same rules against the live server.
 */
class AgentPlanGuardTest extends TestCase
{
    private const LIMITS = ['max_customer_ref_rows' => 80000, 'max_correlated_orders' => 5000];

    /** every restaurant of the account of the recorded plans is above 2: id 1 is someone else's */
    private const MINE = [8, 246, 247];

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: ?string, 1: list<array{0: ?list<int>, 1: ?string, 2: string}>} the refusal and the counts asked */
    private function check(string $name, int $all = 174009, int $window = 17000): array
    {
        CarbonImmutable::setTestNow('2026-12-18 12:00');
        $plans = json_decode(file_get_contents(__DIR__.'/../fixtures/agent-partner-plans.json'), true);
        $asked = [];
        $count = function (?array $restaurants, ?string $since, string $table) use (&$asked, $all, $window) {
            $asked[] = [$restaurants, $since, $table];

            return $since === null ? $all : $window;
        };
        try {
            (new PlanGuard)->check($plans[$name], fn () => self::MINE, $count, self::LIMITS);
        } catch (SqlRejected $e) {
            return [$e->reason, $asked];
        }

        return [null, $asked];
    }

    public static function refused(): array
    {
        return [
            'pseudonym over the whole history' => ['ref_all', 'guard_customers'],
            'interval in months is not read: whole history' => ['ref_months', 'guard_customers'],
            'window joined to the whole history' => ['preagg', 'guard_customers'],
            'correlated NOT EXISTS on the pseudonym' => ['exists_where', 'guard_customers'],
            'correlated EXISTS in the select list' => ['exists_select', 'guard_correlated'],
            'scalar subquery per row' => ['scalar_sub', 'guard_correlated'],
            'order totals after joining the lines' => ['fanout', 'guard_fanout'],
            'the same through a CTE' => ['fanout_cte', 'guard_fanout'],
            'revenue without outcome' => ['no_outcome', 'guard_outcome'],
            'restaurant of another account' => ['foreign', 'guard_restaurant'],
            'restaurant of another account through the join' => ['foreign_name_join', 'guard_restaurant'],
        ];
    }

    #[DataProvider('refused')]
    public function test_a_risky_shape_is_refused(string $name, string $reason): void
    {
        $this->assertSame($reason, $this->check($name)[0]);
    }

    public static function allowed(): array
    {
        return array_map(fn ($n) => [$n], ['ref_window', 'ref_relative', 'ref_interval', 'OK_revenue', 'OK_by_outcome', 'OK_filtered_sum', 'OK_items', 'OK_exists_items', 'OK_window_fn', 'OK_cancelled']);
    }

    #[DataProvider('allowed')]
    public function test_a_legitimate_statement_passes(string $name): void
    {
        $this->assertNull($this->check($name)[0]);
    }

    public function test_the_date_window_is_read_from_the_plan_and_small_accounts_are_never_limited(): void
    {
        $this->assertSame('2026-09-19', $this->check('ref_window')[1][0][1], 'a literal local_date');
        $this->assertSame('2026-09-19', $this->check('ref_relative')[1][0][1], 'CURRENT_DATE - 90');
        $this->assertSame('2026-09-19', $this->check('ref_interval')[1][0][1], "now() - '90 days'");
        foreach (['ref_all', 'preagg', 'exists_where', 'exists_select', 'scalar_sub'] as $name) {
            $this->assertNull($this->check($name, all: 3000, window: 500)[0], $name.' is fine for a small account');
        }
    }
}
