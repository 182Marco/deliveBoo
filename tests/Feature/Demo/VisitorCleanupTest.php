<?php

namespace Tests\Feature\Demo;

use App\Demo\DemoGuard;
use App\Demo\DemoRows;
use App\Demo\DemoState;
use App\Demo\RunLog;
use App\Order;
use App\Reviews\RestaurantRating;
use App\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// Cleanup of the visitors' data on the public demo (§9.14, step 8): inactive visitors go with everything they own,
// old rows without demo_key written with the demo accounts or by guests go, nothing with a demo_key is touched,
// demo accounts and admins never; limits stop it without deleting; off on anything but a demo instance.
// "Now" is 2027-03-01 12:00 UTC: the cutoff is 2026-12-01 12:00.
class VisitorCleanupTest extends TestCase
{
    use RefreshDatabase;

    private const OLD = '2026-11-25 10:00:00';     // 96 days before now

    private const RECENT = '2026-12-03 10:00:00';  // 88 days before now

    protected function setUp(): void
    {
        parent::setUp();
        config(['demo_data.refresh' => true, 'demo_data.instance' => true, 'demo_data.visitor_cleanup' => true]);
        DemoState::put('install', ['status' => DemoGuard::INSTALLED, 'mode' => 'install', 'profile' => 'test', 'epoch' => '2024-01-01',
            'as_of' => '2026-11-23', 'installed_at' => '2026-11-24T08:00:00+00:00']);
        $this->travelTo(Carbon::parse('2027-03-01 12:00:00', 'UTC'));
    }

    private function account(string $email, string $at, string $role = 'customer'): int
    {
        $id = DB::table('users')->insertGetId(['name' => 'V', 'last_name' => 'Visitor', 'email' => $email, 'password' => 'x',
            'created_at' => $at, 'updated_at' => $at]);
        DB::table('users')->where('id', $id)->update(['role' => $role]);

        return $id;
    }

    private function order(array $values, string $at): int
    {
        return DB::table('orders')->insertGetId($values + [
            'price' => 12, 'status' => Order::PAID, 'fulfillment_status' => Order::DELIVERED, 'payment_driver' => 'fake',
            'transaction_id' => 'fake_'.uniqid(), 'customer_name' => 'V', 'customer_lastName' => 'Visitor',
            'customer_email' => 'guest@example.org', 'customer_phone' => '044', 'customer_address' => 'Seestrasse 1',
            'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    private function plate(int $restaurant, string $name, string $at): int
    {
        return DB::table('plates')->insertGetId(['restaurant_id' => $restaurant, 'name' => $name, 'slug' => (string) str($name)->slug(),
            'ingredients' => 'x', 'description' => 'x', 'price' => 9, 'visible' => true, 'availability' => 'available',
            'created_at' => $at, 'updated_at' => $at]);
    }

    /** a visitor who opened a restaurant with a dish, got an order and a review, saved things and has a cart */
    private function restaurateur(string $email, string $at): array
    {
        $user = $this->account($email, $at, 'restaurateur');
        $restaurant = DB::table('restaurants')->insertGetId(['user_id' => $user, 'name' => "Place {$email}", 'slug' => str($email)->slug(),
            'phone' => '1', 'city' => 'Zürich', 'address' => 'a', 'created_at' => $at, 'updated_at' => $at]);
        $plate = $this->plate($restaurant, "Dish {$email}", $at);
        $type = DB::table('types')->value('id');
        DB::table('restaurant_type')->insert(['restaurant_id' => $restaurant, 'type_id' => $type]);
        DB::table('opening_hours')->insert(['restaurant_id' => $restaurant, 'weekday' => 0, 'opens_at' => '11:00', 'closes_at' => '22:00']);
        $ingredient = DB::table('ingredients')->value('id');
        DB::table('plate_ingredient')->insert(['plate_id' => $plate, 'ingredient_id' => $ingredient]);
        $order = $this->order(['restaurant_id' => $restaurant], $at);
        DB::table('order_plate')->insert(['order_id' => $order, 'plate_id' => $plate, 'quantity' => 1, 'unit_price' => 9]);
        $review = DB::table('reviews')->insertGetId(['restaurant_id' => $restaurant, 'order_id' => $order, 'rating' => 5, 'comment' => 'ok',
            'is_current' => true, 'created_at' => $at, 'updated_at' => $at]);
        $demoRestaurant = DB::table('restaurants')->whereNotNull('demo_key')->value('id');
        DB::table('saved_restaurants')->insert(['user_id' => $user, 'restaurant_id' => $demoRestaurant, 'created_at' => $at, 'updated_at' => $at]);
        $cart = DB::table('carts')->insertGetId(['user_id' => $user, 'restaurant_id' => $restaurant, 'created_at' => $at, 'updated_at' => $at]);
        DB::table('cart_items')->insert(['cart_id' => $cart, 'plate_id' => $plate, 'quantity' => 2, 'created_at' => $at, 'updated_at' => $at]);
        DB::table('password_resets')->insert(['email' => $email, 'token' => 'x', 'created_at' => $at]);

        return compact('user', 'restaurant', 'plate', 'order', 'review', 'cart');
    }

    /** row count and key fingerprint of every demo row */
    private function demoRows(): array
    {
        $out = [];
        foreach ([...DemoRows::TABLES, ...DemoRows::PROMOTION_TABLES] as $table) {
            $out[$table] = DB::table($table)->whereNotNull('demo_key')->orderBy('demo_key')->pluck('demo_key')->implode(',');
        }
        $out['lines'] = DB::table('order_plate')->whereIn('order_id', DB::table('orders')->whereNotNull('demo_key')->select('id'))->count();

        return array_map('sha1', $out);
    }

    public function testInactiveVisitorsGoWithEverythingTheyOwnAndActiveOnesStay()
    {
        $gone = $this->restaurateur('gone@example.org', self::OLD);
        $kept = $this->restaurateur('kept@example.org', self::RECENT);
        // an old account that logged in recently is active
        $returning = $this->account('back@example.org', self::OLD);
        DB::table('users')->where('id', $returning)->update(['last_login_at' => self::RECENT]);
        $demo = $this->demoRows();

        $this->artisan('foodsy:demo:visitors')->assertSuccessful();

        $this->assertFalse(DB::table('users')->where('id', $gone['user'])->exists());
        $this->assertFalse(DB::table('restaurants')->where('id', $gone['restaurant'])->exists());
        $this->assertFalse(DB::table('plates')->where('id', $gone['plate'])->exists(), 'dishes are deleted for good, not soft');
        $this->assertFalse(DB::table('orders')->where('id', $gone['order'])->exists(), 'orders of a place that goes');
        $this->assertFalse(DB::table('reviews')->where('id', $gone['review'])->exists());
        foreach (['plate_ingredient' => 'plate_id', 'order_plate' => 'plate_id', 'cart_items' => 'plate_id'] as $table => $column) {
            $this->assertSame(0, DB::table($table)->where($column, $gone['plate'])->count(), $table);
        }
        foreach (['opening_hours', 'restaurant_type'] as $table) {
            $this->assertSame(0, DB::table($table)->where('restaurant_id', $gone['restaurant'])->count(), $table);
        }
        $this->assertSame(0, DB::table('saved_restaurants')->where('user_id', $gone['user'])->count());
        $this->assertFalse(DB::table('carts')->where('id', $gone['cart'])->exists());
        $this->assertSame(0, DB::table('password_resets')->where('email', 'gone@example.org')->count());
        $this->assertSame([], DB::select('PRAGMA foreign_key_check'));

        foreach (['users' => 'user', 'restaurants' => 'restaurant', 'plates' => 'plate', 'orders' => 'order', 'reviews' => 'review'] as $table => $key) {
            $this->assertTrue(DB::table($table)->where('id', $kept[$key])->exists(), "active visitor: {$table}");
        }
        $this->assertTrue(DB::table('users')->where('id', $returning)->exists(), 'logged in 88 days ago');
        $this->assertSame($demo, $this->demoRows(), 'no row with a demo_key touched');
        $this->assertSame(1, RunLog::last('visitors')['counts']['users']);
    }

    public function testOldRowsWrittenWithTheDemoAccountsOrByGuestsGoAndTheAccountsStay()
    {
        $mario = User::where('email', config('demo.accounts.customer.email'))->firstOrFail();
        $owner = User::where('email', config('demo.accounts.restaurateur.email'))->firstOrFail();
        $admin = User::where('email', config('demo.accounts.admin.email'))->firstOrFail();
        $place = $owner->restaurants()->whereNotNull('demo_key')->orderBy('id')->value('id');
        $other = DB::table('restaurants')->whereNotNull('demo_key')->where('id', '<>', $place)->value('id');

        $old = $this->order(['restaurant_id' => $place, 'user_id' => $mario->id, 'customer_email' => $mario->email], self::OLD);
        $oldReview = DB::table('reviews')->insertGetId(['restaurant_id' => $place, 'user_id' => $mario->id, 'order_id' => $old, 'rating' => 1,
            'comment' => 'test', 'is_current' => true, 'created_at' => self::OLD, 'updated_at' => self::OLD]);
        $guest = $this->order(['restaurant_id' => $place], self::OLD);
        $recent = $this->order(['restaurant_id' => $place, 'user_id' => $mario->id, 'customer_email' => $mario->email], self::RECENT);
        $oldDish = $this->plate($place, 'Old test dish', self::OLD);
        $newDish = $this->plate($place, 'New test dish', self::RECENT);
        // a dish still on an order that stays is kept, or the order would lose its line
        $orderedDish = $this->plate($place, 'Ordered test dish', self::OLD);
        DB::table('order_plate')->insert(['order_id' => $recent, 'plate_id' => $orderedDish, 'quantity' => 1, 'unit_price' => 9]);
        DB::table('saved_restaurants')->insert(['user_id' => $mario->id, 'restaurant_id' => $other, 'created_at' => self::OLD, 'updated_at' => self::OLD]);
        $demo = $this->demoRows();
        RestaurantRating::refresh($place);
        $ratingBefore = DB::table('restaurants')->where('id', $place)->value('rating_count');

        $this->artisan('foodsy:demo:visitors')->assertSuccessful();

        $this->assertFalse(DB::table('orders')->where('id', $old)->exists());
        $this->assertFalse(DB::table('reviews')->where('id', $oldReview)->exists());
        $this->assertFalse(DB::table('orders')->where('id', $guest)->exists(), "a guest's old order");
        $this->assertFalse(DB::table('plates')->where('id', $oldDish)->exists());
        $this->assertSame(0, DB::table('saved_restaurants')->where('user_id', $mario->id)->where('restaurant_id', $other)->count());
        $this->assertTrue(DB::table('orders')->where('id', $recent)->exists());
        $this->assertTrue(DB::table('plates')->where('id', $newDish)->exists());
        $this->assertTrue(DB::table('plates')->where('id', $orderedDish)->exists());
        foreach ([$mario, $owner, $admin] as $account) {
            $this->assertTrue(DB::table('users')->where('id', $account->id)->exists(), $account->email);
        }
        $this->assertSame($demo, $this->demoRows());
        $this->assertSame($ratingBefore - 1, DB::table('restaurants')->where('id', $place)->value('rating_count'), 'the rating is recomputed');
    }

    private function promotion(int $restaurant, string $at, array $values = []): int
    {
        return DB::table('promotions')->insertGetId($values + ['restaurant_id' => $restaurant, 'name' => 'Promo', 'kind' => 'percent',
            'scope' => 'items', 'value' => 10, 'status' => 'active', 'created_at' => $at, 'updated_at' => $at]);
    }

    private function redemption(int $promotion, int $order, string $at, array $values = []): int
    {
        return DB::table('promotion_redemptions')->insertGetId($values + ['promotion_id' => $promotion, 'order_id' => $order,
            'discount' => 1.5, 'eligible_subtotal' => 15, 'served_at' => $at, 'status' => 'paid', 'created_at' => $at, 'updated_at' => $at]);
    }

    // §9.14 steps 1–2 (step 10): redemptions, targets and promotions go first; a promotion with redemptions of orders
    // that stay, a recent one or a demo one stays; the counters of a promotion that loses redemptions are recomputed
    public function testPromotionsOfVisitorsAndOldOnesOfTheDemoAccountsGo()
    {
        $gone = $this->restaurateur('gone@example.org', self::OLD);
        $visitorPromo = $this->promotion($gone['restaurant'], self::OLD);
        DB::table('promotion_targets')->insert(['promotion_id' => $visitorPromo, 'plate_id' => $gone['plate']]);
        $visitorRedemption = $this->redemption($visitorPromo, $gone['order'], self::OLD);
        // a visitor whose only recent activity is a promotion edited yesterday stays
        $busy = $this->restaurateur('busy@example.org', self::OLD);
        $busyPromo = $this->promotion($busy['restaurant'], self::OLD, ['updated_at' => self::RECENT]);

        $place = DB::table('restaurants')->where('user_id', User::where('email', config('demo.accounts.restaurateur.email'))->value('id'))
            ->whereNotNull('demo_key')->value('id');
        $demoOrder = DB::table('orders')->whereNotNull('demo_key')->where('restaurant_id', $place)->value('id');
        $oldPromo = $this->promotion($place, self::OLD);
        $softDeleted = $this->promotion($place, self::OLD, ['deleted_at' => self::OLD]);
        $usedPromo = $this->promotion($place, self::OLD);
        $this->redemption($usedPromo, $demoOrder, self::OLD);
        $recentPromo = $this->promotion($place, self::RECENT, ['redemptions_count' => 2, 'discount_total' => 3]);
        $guestOrder = $this->order(['restaurant_id' => $place], self::OLD);
        $this->redemption($recentPromo, $guestOrder, self::OLD);
        $this->redemption($recentPromo, $demoOrder, self::RECENT);
        $demoPromo = $this->promotion($place, self::OLD, ['demo_key' => 'campaign:test']);
        $before = $this->demoRows();

        $this->artisan('foodsy:demo:visitors')->assertSuccessful();

        foreach ([$visitorPromo, $oldPromo, $softDeleted] as $id) {
            $this->assertDatabaseMissing('promotions', ['id' => $id]);
        }
        $this->assertDatabaseMissing('promotion_redemptions', ['id' => $visitorRedemption]);
        $this->assertDatabaseMissing('promotion_targets', ['promotion_id' => $visitorPromo]);
        foreach ([$busyPromo, $usedPromo, $recentPromo, $demoPromo] as $id) {
            $this->assertDatabaseHas('promotions', ['id' => $id]);
        }
        $this->assertDatabaseHas('users', ['id' => $busy['user']]);
        $this->assertDatabaseMissing('orders', ['id' => $guestOrder]);
        $this->assertSame(1, (int) DB::table('promotions')->where('id', $recentPromo)->value('redemptions_count'));
        $this->assertEquals(1.5, (float) DB::table('promotions')->where('id', $recentPromo)->value('discount_total'));
        $this->assertSame($before, $this->demoRows());
    }

    public function testADryRunCountsAndDeletesNothing()
    {
        $gone = $this->restaurateur('gone@example.org', self::OLD);

        $this->artisan('foodsy:demo:visitors', ['--dry-run' => true])->expectsOutputToContain('1 users')->assertSuccessful();

        $this->assertTrue(DB::table('users')->where('id', $gone['user'])->exists());
        $this->assertNull(RunLog::last('visitors'));
    }

    public function testALimitStopsTheCleanupWithoutDeletingAnything()
    {
        $gone = $this->restaurateur('gone@example.org', self::OLD);
        $this->restaurateur('gone-too@example.org', self::OLD);
        config(['demo_data.visitor_max_users' => 1]);

        $this->artisan('foodsy:demo:visitors')->expectsOutputToContain('above the limits')->assertFailed();

        $this->assertTrue(DB::table('users')->where('id', $gone['user'])->exists());
        $this->assertFalse(RunLog::last('visitors')['ok']);
        $this->artisan('foodsy:demo:status')->expectsOutputToContain('last visitors failed')->assertFailed();
    }

    public function testMissingDemoKeysStopTheCleanup()
    {
        $gone = $this->restaurateur('gone@example.org', self::OLD);
        DB::table('users')->where('email', config('demo.accounts.customer.email'))->update(['demo_key' => null]);

        $this->artisan('foodsy:demo:visitors')->expectsOutputToContain('demo accounts carry a demo_key')->assertFailed();

        $this->assertTrue(DB::table('users')->where('id', $gone['user'])->exists());
    }

    public function testOffOnAnythingButADemoInstanceAndInsideMaintain()
    {
        $gone = $this->restaurateur('gone@example.org', self::OLD);

        config(['demo_data.visitor_cleanup' => false]);
        $this->artisan('foodsy:demo:visitors')->expectsOutputToContain('DEMO_VISITOR_CLEANUP=false')->assertFailed();
        config(['demo_data.visitor_cleanup' => true, 'demo_data.instance' => false]);
        $this->artisan('foodsy:demo:visitors')->expectsOutputToContain('DEMO_INSTANCE=true')->assertFailed();
        Artisan::call('foodsy:demo:maintain');
        $this->assertStringContainsString('visitors    skipped', Artisan::output());
        $this->assertTrue(DB::table('users')->where('id', $gone['user'])->exists());

        // on a demo instance maintain runs it first
        config(['demo_data.instance' => true]);
        Artisan::call('foodsy:demo:maintain');
        $this->assertFalse(DB::table('users')->where('id', $gone['user'])->exists());
        $this->assertTrue(RunLog::last('visitors')['ok']);
    }
}
