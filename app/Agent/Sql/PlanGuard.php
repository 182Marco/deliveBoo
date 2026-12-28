<?php

namespace App\Agent\Sql;

use Carbon\CarbonImmutable;
use Closure;

/**
 * Stops a restaurateur's statement BEFORE it runs when it would time out or give a wrong figure
 * (.claude/plans/restaurateur-sql-guardrails.md). It reads the plan of the server (EXPLAIN VERBOSE, FORMAT JSON), where
 * the views are already expanded, so aliases, CTEs or quoting in the model's text do not matter. The planner's row
 * estimates are useless under row-level security (hundreds for 170k orders), so volumes are COUNTED, never estimated.
 *
 * Tenant isolation is not decided here: the row-level security already gives no row of another account. What this adds
 * on that side is an error instead of a silent zero when a statement names a restaurant that is not the account's.
 * Every refusal says what to write instead.
 */
final class PlanGuard
{
    private const CONDITIONS = ['Filter', 'Index Cond', 'Recheck Cond', 'Hash Cond', 'Merge Cond', 'Join Filter', 'One-Time Filter'];

    // the columns a node computes or groups by; the Output of a plain table scan lists every column and says nothing
    private const SCANS = ['Seq Scan', 'Index Scan', 'Index Only Scan', 'Bitmap Heap Scan', 'Bitmap Index Scan', 'Tid Scan'];

    /**
     * @param  array<string, mixed>  $plan  the root node
     * @param  Closure(): list<int>  $mine  restaurants of the account
     * @param  Closure(?list<int>, ?string, string): int  $count  rows of the account: restaurants (null = all), since a day (null = ever), table
     * @param  array{max_customer_ref_rows: int, max_correlated_orders: int}  $limits
     */
    public function check(array $plan, Closure $mine, Closure $count, array $limits): void
    {
        $nodes = $this->flatten($plan);
        $this->ownRestaurants($nodes, $mine);
        $this->money($nodes);
        $this->correlated($nodes, $count, $limits['max_correlated_orders']);
        $this->customerPseudonyms($nodes, $count, $limits['max_customer_ref_rows']);
    }

    /** @return list<array<string, mixed>> every node of the plan */
    private function flatten(array $node): array
    {
        $all = [$node];
        foreach ($node['Plans'] ?? [] as $child) {
            array_push($all, ...$this->flatten($child));
        }

        return $all;
    }

    private function conditions(array $node): string
    {
        return implode("\n", array_filter(array_map(fn ($k) => $node[$k] ?? null, self::CONDITIONS), 'is_string'));
    }

    /** conditions, keys and computed columns of a node */
    private function expressions(array $node): string
    {
        $parts = [$this->conditions($node)];
        $keys = ['Group Key', 'Sort Key'];
        if (! in_array($node['Node Type'] ?? '', self::SCANS, true)) {
            $keys[] = 'Output';
        }
        foreach ($keys as $k) {
            $parts[] = implode("\n", (array) ($node[$k] ?? []));
        }
        // a scan can compute an expression (a pseudonym, a CASE) next to its plain columns
        if (in_array($node['Node Type'] ?? '', self::SCANS, true)) {
            $parts[] = implode("\n", array_filter((array) ($node['Output'] ?? []), fn ($c) => str_contains((string) $c, '(')));
        }

        return implode("\n", $parts);
    }

    /** @return list<string> aliases under which a table is scanned */
    private function aliases(array $nodes, string $table): array
    {
        return array_values(array_unique(array_map(fn ($n) => (string) $n['Alias'], array_filter($nodes, fn ($n) => ($n['Relation Name'] ?? null) === $table))));
    }

    private function ownRestaurants(array $nodes, Closure $mine): void
    {
        $named = [];
        foreach ($nodes as $node) {
            $text = $this->conditions($node);
            $column = ($node['Relation Name'] ?? null) === 'restaurants' ? '(?:restaurant_id|(?<![\w.])(?:'.preg_quote((string) $node['Alias'], '/').'\.)?id)' : 'restaurant_id';
            array_push($named, ...$this->ids($text, $column));
        }
        if ($named === []) {
            return;
        }
        $owned = $mine();
        $foreign = array_values(array_unique(array_diff($named, $owned)));
        if ($foreign) {
            throw new SqlRejected('guard_restaurant', 'Refused: restaurant id '.implode(', ', $foreign).' is not one of this account\'s restaurants, so the result would be an empty set that looks like "no sales". '
                .'Read the ids with SELECT id, name FROM biz_restaurants, or join biz_restaurants and filter by name.');
        }
    }

    /** @return list<int> ids written as constants against a column: "col = 5" or "col = ANY ('{1,2}'::bigint[])" */
    private function ids(string $text, string $column): array
    {
        $ids = [];
        preg_match_all('/'.$column.'\)? = (\d+)\b/', $text, $single);
        foreach ($single[1] as $id) {
            $ids[] = (int) $id;
        }
        preg_match_all('/'.$column.'\)? = ANY \(\'\{([\d,]+)\}\'/', $text, $lists);
        foreach ($lists[1] as $list) {
            array_push($ids, ...array_map('intval', explode(',', $list)));
        }

        return $ids;
    }

    /** money summed from the orders: only with a condition on the outcome, and never after multiplying the orders by their lines */
    private function money(array $nodes): void
    {
        $orders = $this->aliases($nodes, 'orders');
        if (! $orders) {
            return;
        }
        $sum = '/\b(?:sum|avg)\((?:DISTINCT )?\(*(?:'.implode('|', array_map(fn ($a) => preg_quote($a, '/'), $orders)).')\.(?:price|subtotal|discount)\b/';
        foreach ($nodes as $node) {
            $output = implode("\n", (array) ($node['Output'] ?? []));
            if (($node['Node Type'] ?? '') !== 'Aggregate' || ! preg_match($sum, $output)) {
                continue;
            }
            if ($this->multipliedByLines($node)) {
                throw new SqlRejected('guard_fanout', 'Refused: an order amount (price, subtotal, discount) is summed after joining the order lines, so each order is counted once per line and the total is wrong. '
                    .'Sum the amounts from biz_orders alone, or for dishes use biz_order_items: sum(i.quantity * i.unit_price - i.discount). If you need both, aggregate each in its own CTE and join the results.');
            }
            $below = implode("\n", array_map(fn ($n) => $this->expressions($n), $this->flatten($node)));
            if (! str_contains($below, 'status')) {
                throw new SqlRejected('guard_outcome', 'Refused: money is summed over every order, failed, pending and cancelled ones included, which is not revenue. '
                    ."Add WHERE outcome = 'completed' (or group by outcome to show them apart).");
            }
        }
    }

    /** whether an aggregate reads its orders joined to their lines, without a grouping step in between */
    private function multipliedByLines(array $node): bool
    {
        foreach ($node['Plans'] ?? [] as $child) {
            $relationship = $child['Parent Relationship'] ?? '';
            $semi = in_array($node['Join Type'] ?? '', ['Semi', 'Anti'], true) && $relationship === 'Inner';
            if ($relationship === 'SubPlan' || $relationship === 'InitPlan' || $semi || in_array($child['Node Type'], ['Aggregate', 'Unique'], true)) {
                continue;
            }
            if (($child['Relation Name'] ?? null) === 'order_plate' || $this->multipliedByLines($child)) {
                return true;
            }
        }

        return false;
    }

    /** a subquery run again for every row (a correlated EXISTS or scalar subquery) over the orders */
    private function correlated(array $nodes, Closure $count, int $max): void
    {
        $everything = implode("\n", array_map(fn ($n) => $this->expressions($n), $nodes));
        foreach ($nodes as $node) {
            // the row-level security of the order lines is itself a subquery, hashed and run once
            if (($node['Relation Name'] ?? null) === 'order_plate') {
                continue;
            }
            foreach ($node['Plans'] ?? [] as $child) {
                if (($child['Parent Relationship'] ?? '') !== 'SubPlan' || str_contains($everything, 'hashed '.($child['Subplan Name'] ?? ''))) {
                    continue;
                }
                $reads = array_filter($this->flatten($child), fn ($n) => in_array($n['Relation Name'] ?? null, ['orders', 'order_plate'], true));
                if ($reads && $count(null, null, 'orders') > $max) {
                    throw new SqlRejected('guard_correlated', 'Refused: a correlated subquery (EXISTS or a subquery that refers to the outer row) runs once for every order and would time out on this account. '
                        .'Use one pass instead, e.g. min(created_at) OVER (PARTITION BY restaurant_id, customer_ref) in a subquery, or aggregate in a CTE and join it. New against returning customers is already in revenue_opportunities.');
                }
            }
        }
    }

    /** the pseudonym of a customer is computed row by row: the rows that reach it are counted */
    private function customerPseudonyms(array $nodes, Closure $count, int $max): void
    {
        preg_match_all('/customer_ref\(\((\w+)\.customer_email/', implode("\n", array_map(fn ($n) => $this->expressions($n), $nodes)), $m);
        $rows = 0;
        foreach (array_unique($m[1]) as $alias) {
            $restaurants = null;
            $since = null;
            $table = 'orders';
            foreach ($nodes as $node) {
                if (($node['Alias'] ?? null) !== $alias) {
                    continue;
                }
                $table = (string) ($node['Relation Name'] ?? $table);
                $conditions = $this->conditions($node);
                $named = $this->ids($conditions, preg_quote($alias, '/').'\.restaurant_id');
                $restaurants = $named ?: $restaurants;
                $since = $this->since($conditions, $alias) ?? $since;
            }
            $rows += $count($restaurants, $since, $table);
        }
        if ($rows > $max) {
            throw new SqlRejected('guard_customers', 'Refused: customer_ref would be computed for about '.$rows.' rows (limit '.$max.') and the statement would time out. Do not give up, run it narrower and say in the answer what it covers: '
                ."(1) add local_date >= DATE 'YYYY-MM-DD' with a recent start (the last 90 days); or (2) keep the whole history for a few restaurants at a time (restaurant_id IN (...), the busiest ones first, ids from biz_restaurants). "
                .'New against returning customers is already in revenue_opportunities.');
        }
    }

    /**
     * The first day the conditions of a scan allow; null when there is none or it cannot be read for sure (then the whole
     * history is counted). A date behind an OR is not recognised as such: the statement timeout is the backstop.
     */
    private function since(string $conditions, string $alias): ?string
    {
        $column = '(?:'.preg_quote($alias, '/').'\.)?(?:created_at|served_at)';
        $days = [];
        foreach (explode("\n", $conditions) as $line) {
            // local_date: (((o.created_at AT TIME ZONE 'UTC') AT TIME ZONE 'Europe/Zurich'))::date >= '2026-09-01'::date
            preg_match_all('/'.$column.' AT TIME ZONE [^<>=]*?::date (?:>=|>|=) \'(\d{4}-\d{2}-\d{2})/', $line, $local);
            preg_match_all('/'.$column.'\)? (?:>=|>) \'(\d{4}-\d{2}-\d{2})/', $line, $plain);
            array_push($days, ...$local[1], ...$plain[1]);
            // CURRENT_DATE - 90, or a whole number of days: CURRENT_DATE / now() - '90 days'::interval
            preg_match_all('/'.$column.'[^<>=]*(?:>=|>) \(*(?:CURRENT_DATE|now\(\)) - (?:(\d+)\)|\'(\d+) days?\'::interval)/', $line, $relative, PREG_SET_ORDER);
            foreach ($relative as $m) {
                $days[] = CarbonImmutable::now()->subDays((int) ($m[2] ?? $m[1]))->toDateString();
            }
        }

        return $days ? max($days) : null;
    }
}
