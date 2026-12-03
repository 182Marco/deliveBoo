<?php

namespace Tests\Feature\Promotions;

use App\Order;
use App\Plate;
use App\Promotion;
use App\Promotions\Audience;
use App\Promotions\PromotionEngine;
use App\Restaurant;
use App\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// Customer segments (§4): the rules of config/promotions.php on the paid, not cancelled orders of one place, the
// spending bands relative to the place, per-promotion overrides, and the demo data (every segment populated in the
// places of the demo restaurateur). "Now" = the day after the end of the seeded history (SEED_AS_OF 2026-11-23).
class AudienceTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $place;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-24 12:00', 'UTC'));
        $this->place = new Restaurant(['name' => 'Audience Kitchen', 'phone' => '1', 'city' => 'Zürich', 'address' => 'Teststrasse 1', 'price_range' => 2]);
        $this->place->user_id = User::where('role', User::RESTAURATEUR)->value('id');
        $this->place->slug = Restaurant::uniqueSlug('Audience Kitchen');
        $this->place->save();
    }

    private function customer(): User
    {
        return User::factory()->create();
    }

    /** a paid order of $user at the test place, $daysAgo days before now */
    private function order(User $user, int $daysAgo, float $price = 20, string $status = Order::PAID, ?string $fulfillment = Order::DELIVERED): int
    {
        $at = now()->subDays($daysAgo);

        return DB::table('orders')->insertGetId([
            'restaurant_id' => $this->place->id, 'user_id' => $user->id, 'price' => $price, 'status' => $status,
            'fulfillment_status' => $fulfillment, 'customer_name' => 'A', 'customer_lastName' => 'B',
            'customer_email' => $user->email, 'customer_phone' => '1', 'customer_address' => 'x',
            'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    private function segments(User $user): array
    {
        return Audience::customer($user, $this->place)->segments;
    }

    public function testTheProfileReadsOnlyPaidOrdersNotCancelledUpToNow()
    {
        $user = $this->customer();
        $this->order($user, 10, 30);
        $this->order($user, 100, 12.5);
        $this->order($user, 5, 99, Order::FAILED, null);
        $this->order($user, 3, 99, Order::PAID, Order::CANCELLED);
        $this->order($user, -2, 99);

        $profile = Audience::profiles($this->place->id, now(), [90, 180], $user->id)[$user->id];
        $this->assertSame(2, $profile['orders']);
        $this->assertSame(now()->subDays(10)->getTimestamp(), $profile['last']);
        $this->assertSame([90 => 1, 180 => 2], $profile['in']);
        $this->assertSame([90 => 3000, 180 => 4250], $profile['spent']);
        // another place does not count
        $this->assertSame([], Audience::profiles(Restaurant::where('id', '<>', $this->place->id)->value('id'), now(), [90], $user->id));
    }

    public function testTheRulesOfEverySegment()
    {
        $now = now();
        $profile = fn (int $orders, int $lastDaysAgo, array $in = [], array $spent = []) => [
            'orders' => $orders, 'last' => $now->copy()->subDays($lastDaysAgo)->getTimestamp(),
            'in' => $in + [90 => 0, 180 => 0], 'spent' => $spent + [180 => 0],
        ];
        $is = fn (string $segment, ?array $p, ?int $cutoff = null) => Audience::matches($segment, $p, Audience::params($segment), $now, $cutoff);

        $this->assertTrue($is('new', null));
        $this->assertFalse($is('new', $profile(1, 400)));
        // regular: ≥ 4 orders, the last within 90 days
        $this->assertTrue($is('regular', $profile(4, 90)));
        $this->assertFalse($is('regular', $profile(3, 1)));
        $this->assertFalse($is('regular', $profile(10, 91)));
        // frequent: ≥ 3 orders in 90 days
        $this->assertTrue($is('frequent', $profile(3, 1, [90 => 3])));
        $this->assertFalse($is('frequent', $profile(9, 1, [90 => 2])));
        // occasional: 1–2 in 180 days, the last within 60
        $this->assertTrue($is('occasional', $profile(5, 60, [180 => 2])));
        $this->assertFalse($is('occasional', $profile(5, 61, [180 => 2])));
        $this->assertFalse($is('occasional', $profile(5, 10, [180 => 3])));
        // lapsed: ≥ 2 orders, the last between 60 (excluded) and 365 days ago
        $this->assertTrue($is('lapsed', $profile(2, 61)));
        $this->assertTrue($is('lapsed', $profile(2, 365)));
        $this->assertFalse($is('lapsed', $profile(2, 60)));
        $this->assertFalse($is('lapsed', $profile(1, 100)));
        $this->assertFalse($is('lapsed', $profile(2, 366)));
        // spending bands: against the cutoff of the place, never without spending
        $this->assertTrue($is('top_spenders', $profile(1, 1, [], [180 => 5000]), 5000));
        $this->assertFalse($is('top_spenders', $profile(1, 1, [], [180 => 4999]), 5000));
        $this->assertTrue($is('low_spenders', $profile(1, 1, [], [180 => 1000]), 1000));
        $this->assertFalse($is('low_spenders', $profile(1, 200, [], [180 => 0]), 1000));
        $this->assertFalse($is('top_spenders', $profile(1, 1, [], [180 => 5000]), null));
    }

    public function testTheSpendingBandsAreRelativeToThePlace()
    {
        // ten customers who spent 10, 20, … 100 euros in the last 180 days, one only long ago
        $users = [];
        foreach (range(1, 10) as $i) {
            $users[$i] = $this->customer();
            $this->order($users[$i], 10, $i * 10);
        }
        $old = $this->customer();
        $this->order($old, 300, 500);

        $members = Audience::members($this->place->id);
        // top 20 % = the two highest, bottom 50 % = the five lowest; the old customer is in neither
        $this->assertSame(9000, $members['top_spenders']['cutoff']);
        $this->assertSame([$users[9]->id, $users[10]->id], $members['top_spenders']['ids']);
        $this->assertSame(5000, $members['low_spenders']['cutoff']);
        $this->assertSame(array_map(fn ($i) => $users[$i]->id, range(1, 5)), $members['low_spenders']['ids']);
        $this->assertSame(['top_spenders'], array_values(array_intersect($this->segments($users[10]), ['top_spenders', 'low_spenders'])));
        $this->assertNotContains('top_spenders', $this->segments($old));

        // reach = the counts only; "new" = every active customer account without a paid order here
        $reach = Audience::reach($this->place->id);
        $this->assertSame(Audience::SEGMENTS, array_keys($reach));
        $this->assertSame(2, $reach['top_spenders']);
        $this->assertSame(User::where('role', User::CUSTOMER)->whereNull('banned_at')->count() - 11, $reach['new']);
    }

    public function testTheSegmentsOfACustomerAndTheOverridesOfAPromotion()
    {
        $user = $this->customer();
        foreach ([2, 20, 40, 80] as $days) {
            $this->order($user, $days);
        }
        $this->assertSame(['regular', 'frequent'], array_values(array_diff($this->segments($user), ['top_spenders', 'low_spenders'])));

        $customer = Audience::customer($user, $this->place);
        $this->assertTrue($customer->belongsTo('regular'));
        $this->assertFalse($customer->belongsTo('regular', ['min_orders' => 5]));
        // an override with another window reads the profile again
        $this->assertFalse($customer->belongsTo('frequent', ['window_days' => 30]));
        $this->assertTrue($customer->belongsTo('frequent', ['window_days' => 30, 'min_orders' => 2]));
        $this->assertTrue($customer->belongsTo(Promotion::ALL));

        // a guest, a restaurateur, a banned customer: only the promotions for everybody
        $this->assertTrue(Audience::customer(null, $this->place)->isGuest());
        $this->assertTrue(Audience::customer(User::where('role', User::RESTAURATEUR)->first(), $this->place)->isGuest());
        $banned = $this->customer();
        $banned->banned_at = now();
        $this->assertTrue(Audience::customer($banned, $this->place)->isGuest());
        // somebody who never ordered here is new
        $this->assertSame(['new'], $this->segments($this->customer()));
    }

    public function testTheEngineAppliesAPromotionOnlyToItsSegment()
    {
        $regular = $this->customer();
        foreach ([2, 20, 40, 80] as $days) {
            $this->order($regular, $days);
        }
        $plate = (new Plate)->forceFill(['id' => 1, 'price' => 10, 'course' => 'main', 'restaurant_id' => $this->place->id]);
        $promotion = fn (?array $params = null) => tap((new Promotion)->forceFill(['id' => 1, 'restaurant_id' => $this->place->id,
            'name' => 'Regulars', 'kind' => Promotion::PERCENT, 'scope' => Promotion::ITEMS, 'value' => 10, 'audience' => 'regular',
            'audience_params' => $params, 'weekdays' => Promotion::EVERY_DAY, 'status' => Promotion::ACTIVE,
            'redemptions_count' => 0, 'discount_total' => 0]))->setRelation('targets', new Collection);
        $quote = fn (?User $user, ?array $params = null) => PromotionEngine::quote($this->place, [PromotionEngine::line('l1', $plate, 1, 10)],
            CarbonImmutable::now(), Audience::customer($user, $this->place), CarbonImmutable::now(), new Collection([$promotion($params)]))->discount();

        $this->assertSame(100, $quote($regular));
        $this->assertSame(0, $quote($regular, ['min_orders' => 6]));
        $this->assertSame(0, $quote($this->customer()));
        $this->assertSame(0, $quote(null));
    }

    public function testTheSegmentsOfTheDemoPlaces()
    {
        // the reduced test profile: the measure on the full and public profiles is in the plan (§4.2, step 12)
        $owner = User::where('email', config('demo.accounts.restaurateur.email'))->firstOrFail();
        $active = User::where('role', User::CUSTOMER)->whereNull('banned_at')->count();
        foreach ($owner->restaurants()->pluck('id') as $id) {
            $members = Audience::members($id);
            $known = count(Audience::profiles($id, now(), []));
            $this->assertSame($active - $known, $members['new']['count']);
            foreach (['occasional', 'top_spenders', 'low_spenders'] as $segment) {
                $this->assertGreaterThan(0, $members[$segment]['count'], "{$segment} empty in restaurant {$id}");
            }
            // the bands never overlap more than their shares allow
            $this->assertLessThanOrEqual($members['low_spenders']['count'], $members['top_spenders']['count']);
        }
        // the demo customer is new in some places and lapsed in another
        $mario = User::where('email', config('demo.accounts.customer.email'))->firstOrFail();
        $segments = $owner->restaurants()->pluck('id')->flatMap(fn ($id) => Audience::customer($mario, $id)->segments)->unique();
        $this->assertContains('new', $segments);
        $this->assertContains('lapsed', $segments);
    }

    public function testTheExamplesCommand()
    {
        $slug = User::where('email', config('demo.accounts.restaurateur.email'))->firstOrFail()->restaurants()->orderBy('name')->value('slug');

        $this->artisan('foodsy:segment-examples')->expectsOutputToContain('top_spenders')->assertSuccessful();
        $this->artisan('foodsy:segment-examples', ['slug' => $slug, '--limit' => 1])->expectsOutputToContain('foodsy-demo')->assertSuccessful();
        $this->artisan('foodsy:segment-examples', ['--customer' => config('demo.accounts.customer.email')])->expectsOutputToContain('Covered:')->assertSuccessful();
        $this->artisan('foodsy:segment-examples', ['slug' => 'no-such-place'])->assertFailed();
    }
}
