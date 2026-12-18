<?php

namespace Tests\Feature\Agent;

/**
 * The flexibility the agent must keep (the guard must not make it a toy): analytical SQL with the usual functions works.
 *
 * @group pgsql
 */
class AgentAllowedSqlTest extends AgentTestCase
{
    public static function queries(): array
    {
        return [
            'like and ilike' => ["SELECT name FROM restaurants WHERE name ILIKE '%a%' AND city LIKE 'Z%' LIMIT 5"],
            'aggregates' => ['SELECT count(*), sum(price), avg(price), min(price), max(price), stddev(price) FROM plates'],
            'group and having' => ['SELECT course, count(*) n FROM plates GROUP BY course HAVING count(*) > 1 ORDER BY n DESC'],
            'join and cte' => ['WITH p AS (SELECT restaurant_id, avg(price) a FROM plates GROUP BY 1) SELECT r.name, p.a FROM restaurants r JOIN p ON p.restaurant_id = r.id ORDER BY 2 DESC LIMIT 3'],
            'window' => ['SELECT id, rank() OVER (PARTITION BY restaurant_id ORDER BY price DESC), lag(price) OVER (ORDER BY id) FROM plates LIMIT 10'],
            'dates' => ["SELECT date_trunc('month', created_at), extract(year FROM created_at), to_char(created_at, 'YYYY-MM'), age(now(), created_at) FROM restaurant_reviews LIMIT 3"],
            'percentiles' => ['SELECT percentile_cont(0.5) WITHIN GROUP (ORDER BY price) FROM plates'],
            'string and array' => ["SELECT string_agg(name, ', '), array_length(array_agg(id), 1) FROM types"],
            'case coalesce cast' => ["SELECT CASE WHEN price > 10 THEN 'high' ELSE 'low' END, coalesce(calories, 0)::int, price::numeric(8,2)::text FROM plates LIMIT 5"],
            'set operations' => ['SELECT id FROM restaurants UNION SELECT id FROM restaurants'],
            'subquery' => ['SELECT * FROM restaurants WHERE id IN (SELECT restaurant_id FROM plates WHERE price < 8)'],
            'generate_series' => ['SELECT * FROM generate_series(1, 10)'],
            'current date' => ['SELECT current_date, current_timestamp, now()'],
            'allergen safety' => ["SELECT plate_id FROM plate_allergen_safety WHERE allergen_code = 'peanuts' AND status = 'free_declared' LIMIT 5"],
            'math' => ['SELECT round(avg(price), 2), ceil(avg(price)), floor(1.5), abs(-1), power(2, 3) FROM plates'],
            'json' => ["SELECT jsonb_build_object('a', count(*)) FROM plates"],
        ];
    }

    /** @dataProvider queries */
    #[\PHPUnit\Framework\Attributes\DataProvider('queries')]
    public function test_the_query_runs(string $sql): void
    {
        $result = $this->ask($sql, $this->guest());
        $this->assertNotEmpty($result->columns);
    }

    public function test_the_partner_can_do_analytics_on_the_business_views(): void
    {
        $owner = $this->ownerWithOrders();
        $r = $this->ask("SELECT local_weekday, local_hour, count(*) orders, sum(price) revenue, count(DISTINCT customer_ref) customers FROM biz_orders WHERE outcome = 'completed' GROUP BY 1, 2 ORDER BY 1, 2", $this->actor($owner));
        $this->assertGreaterThan(0, count($r->rows));
        $r = $this->ask("SELECT i.plate_name, sum(i.quantity) FROM biz_order_items i JOIN biz_orders o ON o.id = i.order_id WHERE o.outcome = 'completed' GROUP BY 1 ORDER BY 2 DESC LIMIT 5", $this->actor($owner));
        $this->assertGreaterThan(0, count($r->rows));
    }
}
