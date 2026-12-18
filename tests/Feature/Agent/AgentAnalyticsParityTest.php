<?php

namespace Tests\Feature\Agent;

use App\Analytics\OrderMetrics;
use App\Analytics\Period;
use Illuminate\Http\Request;

/**
 * Phase 8: what a restaurateur gets from the assistant adds up to what the statistics page of the partner area shows. One definition of
 * "revenue" (completed orders), one scope (their own restaurants), so the two can never tell different stories.
 *
 * @group pgsql
 */
class AgentAnalyticsParityTest extends AgentTestCase
{
    public function test_the_totals_of_the_assistant_match_the_statistics_of_the_partner_area(): void
    {
        $owner = $this->ownerWithOrders();
        $period = Period::forPartner(Request::create('/', 'GET', ['from' => '2026-01-01', 'to' => '2026-11-22']), $owner->id);
        $totals = OrderMetrics::totals($period);
        $this->assertGreaterThan(0, $totals['completed_orders'], 'the test data has orders for this owner in 2026');

        $row = $this->ask("SELECT count(*) FILTER (WHERE outcome = 'completed') AS completed_orders,
                coalesce(sum(price) FILTER (WHERE outcome = 'completed'), 0) AS completed_value,
                count(*) FILTER (WHERE outcome = 'in_progress') AS in_progress_orders,
                count(*) FILTER (WHERE outcome = 'cancelled') AS cancelled_orders,
                count(*) FILTER (WHERE outcome = 'failed') AS failed_orders,
                count(DISTINCT customer_ref) FILTER (WHERE outcome IN ('completed', 'in_progress')) AS customers
            FROM biz_orders WHERE created_at >= '2026-01-01' AND created_at < '2026-11-23'", $this->actor($owner))->rows[0];

        $this->assertSame((int) $totals['completed_orders'], (int) $row[0]);
        $this->assertEqualsWithDelta((float) $totals['completed_value'], (float) $row[1], 0.005);
        $this->assertSame((int) $totals['in_progress_orders'], (int) $row[2]);
        $this->assertSame((int) $totals['cancelled_orders'], (int) $row[3]);
        $this->assertSame((int) $totals['failed_orders'], (int) $row[4]);
        // distinct customers are counted by the pseudonym, never summed over restaurants
        $this->assertSame((int) $totals['customers'], (int) $row[5]);
    }

    public function test_a_single_restaurant_matches_its_own_statistics(): void
    {
        $owner = $this->ownerWithOrders();
        $restaurant = (int) $this->scalar('SELECT restaurant_id FROM biz_orders GROUP BY restaurant_id ORDER BY count(*) DESC LIMIT 1', $this->actor($owner));
        $period = Period::forPartner(Request::create('/', 'GET', ['from' => '2026-01-01', 'to' => '2026-11-22']), $owner->id, $restaurant);
        $totals = OrderMetrics::totals($period);
        $sql = $this->ask("SELECT count(*) FILTER (WHERE outcome = 'completed'), coalesce(sum(price) FILTER (WHERE outcome = 'completed'), 0)
            FROM biz_orders WHERE restaurant_id = {$restaurant} AND created_at >= '2026-01-01' AND created_at < '2026-11-23'", $this->actor($owner))->rows[0];
        $this->assertSame((int) $totals['completed_orders'], (int) $sql[0]);
        $this->assertEqualsWithDelta((float) $totals['completed_value'], (float) $sql[1], 0.005);
    }

    public function test_the_months_after_36_come_from_the_monthly_table_and_agree_with_the_detail(): void
    {
        $owner = $this->ownerWithOrders();
        $actor = $this->actor($owner);
        $scope = 'o:'.$owner->id;
        $rows = $this->ask("SELECT month, completed_orders, completed_value FROM biz_stats_monthly WHERE scope_key = '{$scope}' ORDER BY month DESC LIMIT 1", $actor)->rows;
        if ($rows === []) {
            $this->markTestSkipped('The test data has no monthly aggregates for this owner yet.');
        }
        [$month, $orders, $value] = $rows[0];
        $detail = $this->ask("SELECT count(*) FILTER (WHERE outcome = 'completed'), coalesce(sum(price) FILTER (WHERE outcome = 'completed'), 0) FROM biz_orders
            WHERE date_trunc('month', created_at) = '{$month}'::timestamp", $actor)->rows[0];
        $this->assertSame((int) $orders, (int) $detail[0]);
        $this->assertEqualsWithDelta((float) $value, (float) $detail[1], 0.005);
    }
}
