<?php

namespace Tests\Feature\Promotions;

use App\Order;
use App\Promotion;
use App\Promotions\Audience;
use App\Promotions\PromotionEngine;
use App\Restaurant;
use App\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// The customer segments of a restaurant (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §4) on orders written by the test, at
// a fixed "now". Days are counted back from now, never from a fixed date.
class AudienceTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $now;

    private Restaurant $rest;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->now = CarbonImmutable::parse('2026-12-18 12:00:00', 'UTC');
        $this->rest = $this->restaurant('Audience Kitchen');
    }

    private function restaurant(string $name): Restaurant
    {
        $r = new Restaurant(['name' => $name, 'phone' => '1', 'city' => 'Zürich', 'address' => 'Via Test 1']);
        $r->user_id = User::firstOrFail()->id;
        $r->slug = Restaurant::uniqueSlug($name);
        $r->save();

        return $r;
    }

    private function customer(): User
    {
        return User::factory()->create();
    }

    /** a paid order $daysAgo days before now; $status / $fulfillment to write orders that must not count */
    private function order(User $user, int $daysAgo, float $price = 20, ?Restaurant $at = null, string $status = Order::PAID, ?string $fulfillment = null): void
    {
        $when = $this->now->subDays($daysAgo)->toDateTimeString();
        DB::table('orders')->insert([
            'price' => $price, 'customer_name' => 'T', 'customer_lastName' => 'T', 'customer_email' => $user->email,
            'customer_phone' => '1', 'customer_address' => 'a', 'restaurant_id' => ($at ?? $this->rest)->id, 'user_id' => $user->id,
            'status' => $status, 'fulfillment_status' => $fulfillment, 'created_at' => $when, 'updated_at' => $when,
        ]);
    }

    private function audience(?CarbonImmutable $now = null): Audience
    {
        return new Audience($now ?? $this->now);
    }

    private function segments(User $user, ?CarbonImmutable $now = null): array
    {
        return $this->audience($now)->segmentsOf($user->id, $this->rest->id);
    }

    public function testARegularHasManyOrdersAndOrderedRecently()
    {
        $user = $this->customer();
        foreach ([5, 10, 40, 70, 200] as $d) {
            $this->order($user, $d);
        }

        $this->assertEqualsCanonicalizing(['regular', 'frequent'], array_values(array_intersect($this->segments($user), ['regular', 'frequent', 'occasional', 'lapsed', 'new'])));
    }

    public function testAnOccasionalHasOneOrTwoRecentOrders()
    {
        $user = $this->customer();
        $this->order($user, 30);
        $this->order($user, 100);

        $segments = $this->segments($user);
        $this->assertContains('occasional', $segments);
        $this->assertNotContains('regular', $segments);
        $this->assertNotContains('frequent', $segments);
        $this->assertNotContains('lapsed', $segments);
    }

    public function testALapsedCustomerOrderedMoreThanOnceButNotForTwoMonths()
    {
        $user = $this->customer();
        foreach ([100, 150, 200] as $d) {
            $this->order($user, $d);
        }

        $this->assertContains('lapsed', $this->segments($user));
        $this->assertNotContains('occasional', $this->segments($user), 'the last order is older than 60 days');
        $this->assertNotContains('regular', $this->segments($user));
    }

    public function testASingleOldOrderIsNoSegmentAndNoOrderIsNew()
    {
        $once = $this->customer();
        $this->order($once, 400);
        $this->assertSame([], array_values(array_diff($this->segments($once), ['low_spenders', 'top_spenders'])));

        $never = $this->customer();
        $this->assertSame(['new'], $this->segments($never));
    }

    public function testOnlyPaidOrdersNotCancelledAtThisRestaurantCount()
    {
        $user = $this->customer();
        $this->order($user, 3, 20, null, Order::FAILED);
        $this->order($user, 4, 20, null, Order::PENDING);
        $this->order($user, 5, 20, null, Order::PAID, Order::CANCELLED);
        $this->order($user, 6, 20, $this->restaurant('Another Kitchen'));

        $this->assertSame(['new'], $this->segments($user), 'nothing counts here: new customer of this restaurant');
    }

    public function testTheSegmentsFollowTheRealTime()
    {
        $user = $this->customer();
        foreach ([5, 10, 40, 70, 200] as $d) {
            $this->order($user, $d);
        }

        $later = $this->now->addDays(100);
        $this->assertNotContains('regular', $this->segments($user, $later), 'the last order is now 105 days old');
        $this->assertContains('lapsed', $this->segments($user, $later));
        $this->assertNotContains('lapsed', $this->segments($user, $this->now->addDays(4 * 365)), 'after more than a year it is just gone');
    }

    public function testTheSpendersAreRelativeToTheCustomersOfTheRestaurant()
    {
        $spent = [10, 20, 30, 40, 100];
        $users = array_map(fn ($amount) => tap($this->customer(), fn ($u) => $this->order($u, 30, $amount)), $spent);

        // the thresholds depend on the share asked: 20 % = 1 of 5 customers, 50 % = 3 of 5
        $this->assertSame(['top' => 100.0, 'low' => 10.0], $this->audience()->spendCutoffs($this->rest->id, 180, 0.2));
        $this->assertSame(['top' => 30.0, 'low' => 30.0], $this->audience()->spendCutoffs($this->rest->id, 180, 0.5));
        $this->assertContains('top_spenders', $this->segments($users[4]));
        $this->assertNotContains('top_spenders', $this->segments($users[3]));
        foreach ([0, 1, 2] as $i) {
            $this->assertContains('low_spenders', $this->segments($users[$i]), "spent {$spent[$i]}");
        }
        $this->assertNotContains('low_spenders', $this->segments($users[3]));
        $this->assertNull($this->audience()->spendCutoffs($this->restaurant('Nobody Kitchen')->id));
    }

    public function testACustomerWhoSpentNothingInTheWindowIsNeitherAHighNorALowSpender()
    {
        $old = $this->customer();
        $this->order($old, 300, 500);
        $this->order($this->customer(), 10, 10);

        $this->assertNotContains('top_spenders', $this->segments($old));
        $this->assertNotContains('low_spenders', $this->segments($old));
    }

    public function testTheCountsAreTheCustomersOfTheRestaurantInEachSegment()
    {
        $regular = $this->customer();
        foreach ([5, 10, 40, 70] as $d) {
            $this->order($regular, $d);
        }
        $occasional = $this->customer();
        $this->order($occasional, 20);
        $lapsed = $this->customer();
        $this->order($lapsed, 100);
        $this->order($lapsed, 120);

        $counts = $this->audience()->counts($this->rest->id);

        $this->assertSame(1, $counts['regular']);
        $this->assertSame(1, $counts['frequent']);
        $this->assertSame(1, $counts['occasional']);
        $this->assertSame(1, $counts['lapsed']);
        $this->assertNull($counts['new'], 'new is everyone without an order: no count');
    }

    public function testAPromotionOverridesTheThresholdsOfItsSegment()
    {
        $user = $this->customer();
        $this->order($user, 10);
        $this->order($user, 20);

        $default = (new Promotion)->forceFill(['audience' => 'regular']);
        $relaxed = (new Promotion)->forceFill(['audience' => 'regular', 'audience_params' => ['orders' => 2, 'last_days' => 30]]);
        $qualifier = $this->audience()->qualifier($user->id, $this->rest->id);

        $this->assertFalse($qualifier($default), '2 orders are not 4');
        $this->assertTrue($qualifier($relaxed));
        $this->assertTrue($qualifier((new Promotion)->forceFill(['audience' => 'all'])));
        // a window the defaults do not use
        $this->assertTrue($qualifier((new Promotion)->forceFill(['audience' => 'frequent', 'audience_params' => ['orders' => 2, 'days' => 30]])));
        $this->assertFalse($qualifier((new Promotion)->forceFill(['audience' => 'frequent', 'audience_params' => ['orders' => 3, 'days' => 30]])));
    }

    public function testAGuestQualifiesOnlyForPromotionsForEveryone()
    {
        $qualifier = $this->audience()->qualifier(null, $this->rest->id);

        $this->assertTrue($qualifier((new Promotion)->forceFill(['audience' => 'all'])));
        $this->assertFalse($qualifier((new Promotion)->forceFill(['audience' => 'new'])));
    }

    public function testTheExamplesAreOnlyAccountsOfTheDemoSystem()
    {
        $demo = $this->customer();
        $real = $this->customer();
        foreach ([$demo, $real] as $u) {
            $this->order($u, 20);
        }
        DB::table('users')->where('id', $demo->id)->update(['demo_key' => 'demo:test:1']);

        $this->assertSame([$demo->email], $this->audience()->examples($this->rest->id, 'occasional'));
    }

    public function testTheEngineGivesAPromotionForRegularsOnlyToRegulars()
    {
        $regular = $this->customer();
        foreach ([5, 10, 40, 70] as $d) {
            $this->order($regular, $d);
        }
        $other = $this->customer();
        $promotion = (new Promotion)->forceFill([
            'id' => 1, 'name' => 'Regulars', 'status' => Promotion::ACTIVE, 'kind' => Promotion::PERCENT, 'scope' => Promotion::SCOPE_ITEMS,
            'value' => 10, 'audience' => 'regular', 'weekdays' => Promotion::EVERY_DAY, 'stackable' => false, 'redemptions_count' => 0, 'discount_total' => 0,
        ])->setRelation('targets', collect());
        $lines = [['line' => 'a', 'plate_id' => 1, 'course' => 'pizza', 'base' => 10, 'extras' => 0, 'quantity' => 1]];
        $engine = new PromotionEngine;

        $this->assertSame(1.0, $engine->quote([$promotion], $lines, $this->now, $this->audience()->qualifier($regular->id, $this->rest->id))->discount);
        $this->assertSame(0.0, $engine->quote([$promotion], $lines, $this->now, $this->audience()->qualifier($other->id, $this->rest->id))->discount);
        $this->assertSame(0.0, $engine->quote([$promotion], $lines, $this->now, $this->audience()->qualifier(null, $this->rest->id))->discount);
    }
}
