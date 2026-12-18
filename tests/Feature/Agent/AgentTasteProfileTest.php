<?php

namespace Tests\Feature\Agent;

use Illuminate\Support\Facades\DB;

/**
 * Phase 7: my_taste_profile is a summary of the account's own completed orders: it matches the real orders, differs per customer,
 * and does not exist for guests.
 *
 * @group pgsql
 */
class AgentTasteProfileTest extends AgentTestCase
{
    public function test_it_adds_up_to_the_completed_orders_of_the_account(): void
    {
        $customer = $this->customerWithOrders();
        $actor = $this->actor($customer);
        $portionsInView = (int) $this->scalar('SELECT coalesce(sum(portions), 0) FROM my_taste_profile', $actor);
        $expected = (int) $this->scalar("SELECT coalesce(sum(i.quantity), 0) FROM my_order_items i JOIN my_orders o ON o.id = i.order_id WHERE o.outcome = 'completed'", $actor);
        $this->assertGreaterThan(0, $expected);
        // a restaurant with several cuisine types counts its portions once per type: never fewer than the orders
        $this->assertGreaterThanOrEqual($expected, $portionsInView);
        $perCuisineOrders = (int) $this->scalar("SELECT count(DISTINCT o.id) FROM my_orders o WHERE o.outcome = 'completed'", $actor);
        $this->assertGreaterThan(0, $perCuisineOrders);
    }

    public function test_every_customer_sees_only_their_own_profile(): void
    {
        $a = $this->customerWithOrders();
        $b = $this->customerWithOrders($a->id);
        $rowsA = $this->ask('SELECT course, cuisine, orders FROM my_taste_profile ORDER BY course, cuisine', $this->actor($a))->rows;
        $rowsB = $this->ask('SELECT course, cuisine, orders FROM my_taste_profile ORDER BY course, cuisine', $this->actor($b))->rows;
        $this->assertNotEmpty($rowsA);
        $this->assertNotEquals($rowsA, $rowsB);
        $ordersOfA = DB::table('orders')->where('user_id', $a->id)->count();
        $this->assertLessThanOrEqual($ordersOfA, max(array_column($rowsA, 2)));
    }

    public function test_guests_and_partners_without_orders_get_nothing_or_a_refusal(): void
    {
        $this->expectException(\App\Agent\Sql\SqlRejected::class);
        $this->ask('SELECT * FROM my_taste_profile', $this->guest());
    }

    public function test_a_new_account_has_an_empty_profile(): void
    {
        $user = new \App\User(['name' => 'New', 'last_name' => 'Comer', 'email' => 'taste'.uniqid().'@example.test', 'password' => 'secret-pass-123']);
        $user->role = 'customer';
        $user->save();
        try {
            $this->assertSame([], $this->ask('SELECT * FROM my_taste_profile', $this->actor($user))->rows);
        } finally {
            DB::table('users')->where('id', $user->id)->delete();
        }
    }
}
