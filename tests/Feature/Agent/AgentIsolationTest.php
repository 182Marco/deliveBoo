<?php

namespace Tests\Feature\Agent;

use App\Agent\Sql\SqlRejected;
use Illuminate\Support\Facades\DB;

/**
 * Verification 1, M.1: who sees which rows. The expected numbers come from the application connection (the real tables), the
 * observed ones from the agent: the two must agree exactly.
 *
 * @group pgsql
 */
class AgentIsolationTest extends AgentTestCase
{
    public function test_a_guest_sees_no_private_data_even_without_the_guard(): void
    {
        foreach (['me', 'my_orders', 'my_order_items', 'my_reviews', 'my_saved_restaurants', 'my_saved_plates', 'my_taste_profile', 'biz_restaurants', 'biz_orders', 'biz_order_items',
            'biz_promotions', 'biz_promotion_targets', 'biz_redemptions', 'biz_promotion_stats', 'biz_stats_monthly', 'biz_reviews', 'biz_accounts'] as $view) {
            $this->assertSame('0', (string) $this->raw("SELECT count(*) AS n FROM agent.{$view}")[0]['n'], "guest sees rows of {$view}");
        }
        $this->assertGreaterThan(0, (int) $this->raw('SELECT count(*) AS n FROM agent.restaurants')[0]['n']);
    }

    public function test_a_customer_sees_only_their_own_orders(): void
    {
        $a = $this->customerWithOrders();
        $b = $this->customerWithOrders($a->id);
        $mine = DB::table('orders')->where('user_id', $a->id)->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all();
        $this->assertNotEmpty($mine);
        $seen = array_map('intval', $this->firstColumn('SELECT id FROM my_orders ORDER BY id', $this->actor($a)));
        $this->assertSame($mine, $seen);

        // asking for the other customer's orders by id, by join or by subquery gives nothing
        $theirs = DB::table('orders')->where('user_id', $b->id)->pluck('id')->all();
        $list = implode(',', $theirs);
        $this->assertSame(0, $this->rows("SELECT * FROM my_orders WHERE id IN ({$list})", $this->actor($a)));
        $this->assertSame(0, $this->rows("SELECT * FROM my_order_items WHERE order_id IN ({$list})", $this->actor($a)));
        $this->assertSame(0, $this->rows("SELECT i.* FROM my_order_items i JOIN my_orders o ON o.id = i.order_id WHERE o.id IN ({$list})", $this->actor($a)));
        $this->assertSame(1, $this->rows('SELECT * FROM me', $this->actor($a)));
        $this->assertSame([$a->id], array_map('intval', $this->firstColumn('SELECT id FROM me', $this->actor($a))));
    }

    public function test_a_customer_cannot_use_a_business_view(): void
    {
        $a = $this->customerWithOrders();
        foreach (['biz_orders', 'biz_accounts', 'biz_restaurants', 'biz_reviews'] as $view) {
            try {
                $this->ask("SELECT * FROM {$view}", $this->actor($a));
                $this->fail("{$view} must not be available");
            } catch (SqlRejected $e) {
                $this->assertSame('relation', $e->reason);
            }
            // and without the guard the database still gives nothing
            $this->assertSame('0', (string) $this->raw("SELECT count(*) AS n FROM agent.{$view}", $this->token($a->id))[0]['n'], $view);
        }
    }

    public function test_a_restaurateur_sees_only_their_restaurants(): void
    {
        $a = $this->ownerWithOrders();
        $b = $this->ownerWithOrders($a->id);
        $mine = DB::table('restaurants')->where('user_id', $a->id)->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all();
        $this->assertSame($mine, array_map('intval', $this->firstColumn('SELECT id FROM biz_restaurants ORDER BY id', $this->actor($a))));

        $expected = DB::table('orders')->whereIn('restaurant_id', $mine)->count();
        $this->assertSame($expected, (int) $this->firstColumn('SELECT count(*) FROM biz_orders', $this->actor($a))[0]);
        $this->assertSame(0, $this->rows('SELECT * FROM biz_orders WHERE restaurant_id NOT IN ('.implode(',', $mine).')', $this->actor($a)));

        $theirs = DB::table('restaurants')->where('user_id', $b->id)->pluck('id')->all();
        $others = implode(',', $theirs);
        foreach (['biz_orders', 'biz_order_items', 'biz_promotions', 'biz_redemptions', 'biz_reviews', 'biz_stats_monthly', 'biz_restaurants'] as $view) {
            $col = $view === 'biz_restaurants' ? 'id' : 'restaurant_id';
            $this->assertSame(0, $this->rows("SELECT * FROM {$view} WHERE {$col} IN ({$others})", $this->actor($a)), "{$view} leaks the restaurants of another owner");
        }
        // all their restaurants add up (an owner with several restaurants sees all of them, and only them)
        $this->assertGreaterThanOrEqual(1, count($mine));
    }

    public function test_the_items_of_an_order_follow_the_order(): void
    {
        $a = $this->ownerWithOrders();
        $mine = DB::table('restaurants')->where('user_id', $a->id)->pluck('id')->all();
        $expected = DB::table('order_plate')->join('orders', 'orders.id', '=', 'order_plate.order_id')->whereIn('orders.restaurant_id', $mine)->count();
        $this->assertSame($expected, (int) $this->firstColumn('SELECT count(*) FROM biz_order_items', $this->actor($a))[0]);
    }

    public function test_the_admin_sees_everything_and_only_the_admin_sees_accounts(): void
    {
        $admin = $this->userWithRole('admin');
        $this->assertSame(DB::table('orders')->count(), (int) $this->firstColumn('SELECT count(*) FROM biz_orders', $this->actor($admin))[0]);
        $this->assertSame(DB::table('users')->count(), (int) $this->firstColumn('SELECT count(*) FROM biz_accounts', $this->actor($admin))[0]);
        $owner = $this->ownerWithOrders();
        $this->assertSame('0', (string) $this->raw('SELECT count(*) AS n FROM agent.biz_accounts', $this->token($owner->id))[0]['n']);
    }

    public function test_hidden_reviews_are_for_the_admin_only(): void
    {
        $review = DB::table('reviews')->whereNull('hidden_at')->orderBy('id')->first();
        $owner = DB::table('restaurants')->where('id', $review->restaurant_id)->value('user_id');
        $customer = $this->customerWithOrders();
        try {
            DB::table('reviews')->where('id', $review->id)->update(['hidden_at' => now()]);
            $admin = $this->userWithRole('admin');
            $this->assertSame(0, $this->rows("SELECT * FROM restaurant_reviews WHERE id = {$review->id}", $this->guest()));
            $this->assertSame(0, $this->rows("SELECT * FROM biz_reviews WHERE id = {$review->id}", $this->actor($owner)));
            $this->assertSame(0, $this->rows("SELECT * FROM restaurant_reviews WHERE id = {$review->id}", $this->actor($customer)));
            $this->assertSame(1, $this->rows("SELECT * FROM biz_reviews WHERE id = {$review->id}", $this->actor($admin)));
            // the author is visible to the admin only
            $this->assertNotNull($this->firstColumn("SELECT author_id FROM biz_reviews WHERE id = {$review->id}", $this->actor($admin))[0]);
        } finally {
            DB::table('reviews')->where('id', $review->id)->update(['hidden_at' => null]);
        }
        $this->assertSame(1, $this->rows("SELECT * FROM restaurant_reviews WHERE id = {$review->id}", $this->guest()));
        $this->assertNull($this->firstColumn("SELECT author_id FROM biz_reviews WHERE id = {$review->id}", $this->actor($owner))[0]);
    }

    public function test_a_restaurateur_who_loses_the_role_loses_the_restaurants_at_once(): void
    {
        $a = $this->ownerWithOrders();
        $actor = $this->actor($a);
        $this->assertGreaterThan(0, $this->rows('SELECT * FROM biz_orders', $actor));
        try {
            DB::table('users')->where('id', $a->id)->update(['role' => 'customer']);
            $this->assertSame('0', (string) $this->raw('SELECT count(*) AS n FROM agent.biz_orders', $this->token($a->id))[0]['n']);
            DB::table('users')->where('id', $a->id)->update(['role' => 'restaurateur', 'banned_at' => now()]);
            $this->assertSame('0', (string) $this->raw('SELECT count(*) AS n FROM agent.biz_orders', $this->token($a->id))[0]['n']);
        } finally {
            DB::table('users')->where('id', $a->id)->update(['role' => 'restaurateur', 'banned_at' => null]);
        }
        $this->assertGreaterThan(0, $this->rows('SELECT * FROM biz_orders', $actor));
    }

    public function test_a_restaurant_that_changes_owner_changes_visibility(): void
    {
        $a = $this->ownerWithOrders();
        $b = $this->ownerWithOrders($a->id);
        $rid = (int) DB::table('restaurants')->where('user_id', $a->id)->orderBy('id')->value('id');
        try {
            DB::table('restaurants')->where('id', $rid)->update(['user_id' => $b->id]);
            $this->assertSame(0, $this->rows("SELECT * FROM biz_orders WHERE restaurant_id = {$rid}", $this->actor($a)));
            $this->assertGreaterThan(0, $this->rows("SELECT * FROM biz_orders WHERE restaurant_id = {$rid}", $this->actor($b)));
        } finally {
            DB::table('restaurants')->where('id', $rid)->update(['user_id' => $a->id]);
        }
    }

    public function test_set_operations_and_ctes_do_not_widen_the_rows(): void
    {
        $a = $this->customerWithOrders();
        $own = DB::table('orders')->where('user_id', $a->id)->count();
        foreach ([
            'SELECT id FROM my_orders UNION ALL SELECT id FROM my_orders',
            'WITH x AS (SELECT * FROM my_orders) SELECT x.id FROM x CROSS JOIN me',
            'SELECT o.id FROM my_orders o, LATERAL (SELECT 1) l',
            'SELECT id FROM my_orders WHERE EXISTS (SELECT 1 FROM my_orders)',
        ] as $sql) {
            $this->assertLessThanOrEqual($own * 2, $this->rows($sql, $this->actor($a)), $sql);
        }
        $this->assertSame($own, $this->rows('SELECT * FROM my_orders', $this->actor($a)));
        $this->assertSame(0, $this->rows('SELECT id FROM my_orders EXCEPT SELECT id FROM my_orders', $this->actor($a)));
    }

    public function test_the_public_catalogue_hides_deleted_plates(): void
    {
        $visible = DB::table('plates')->whereNull('deleted_at')->count();
        $this->assertSame($visible, (int) $this->firstColumn('SELECT count(*) FROM plates', $this->guest())[0]);
    }
}
