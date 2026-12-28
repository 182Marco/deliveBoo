<?php

namespace Tests\Feature\Agent;

use App\Agent\AgentRunner;
use App\Agent\Llm\FakeLlmClient;
use App\Agent\Llm\LlmTurn;
use App\Agent\Prompt\PromptBuilder;
use App\Agent\Sql\Actor;
use App\Agent\Tools\RevenueOpportunitiesTool;
use App\Order;
use App\Promotion;
use App\Restaurant;
use App\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The server-side revenue analysis of a restaurateur (tool revenue_opportunities): scope, completeness, money definitions, audit. */
class RevenueOpportunitiesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // the seeded history ends on 2026-11-23 (phpunit.xml)
        $this->travelTo(CarbonImmutable::parse('2026-11-23 22:00', 'UTC'));
    }

    private function owner(): User
    {
        return User::where('email', config('demo.accounts.restaurateur.email'))->firstOrFail();
    }

    private function actor(User $user): Actor
    {
        return Actor::forUser($user);
    }

    /** @return array<string, mixed> */
    private function analyse(User $user, array $input = []): array
    {
        [$text, $error] = (new RevenueOpportunitiesTool)->execute($input, $this->actor($user));
        $this->assertFalse($error, $text);

        return json_decode(substr($text, strpos($text, '{')), true);
    }

    private function completed(array $ids, int $days): \Illuminate\Database\Query\Builder
    {
        $from = CarbonImmutable::now(Restaurant::TIMEZONE)->subDays($days - 1)->startOfDay()->utc();

        return DB::table('orders')->whereIn('restaurant_id', $ids)->where('status', Order::PAID)->where('fulfillment_status', Order::DELIVERED)
            ->where('created_at', '>=', $from->toDateTimeString())->where('created_at', '<=', now()->toDateTimeString());
    }

    public function test_an_owner_with_several_restaurants_gets_every_one_of_them_and_only_them(): void
    {
        $owner = $this->owner();
        $mine = Restaurant::where('user_id', $owner->id)->pluck('name', 'id');
        $this->assertGreaterThan(1, $mine->count());

        $r = $this->analyse($owner);

        $this->assertEqualsCanonicalizing($mine->values()->all(), array_column($r['restaurants'], 'restaurant'));
        $ids = $mine->keys()->all();
        $this->assertSame($this->completed($ids, $r['period']['days'])->count(), $r['totals']['completed_orders']);
        $this->assertEqualsWithDelta((float) $this->completed($ids, $r['period']['days'])->sum('price'), $r['totals']['paid_eur'], 0.01);
        $this->assertEqualsWithDelta($r['totals']['paid_eur'], array_sum(array_column($r['restaurants'], 'paid_eur')), 0.01);
        $this->assertEqualsWithDelta($r['totals']['paid_eur'], array_sum(array_column($r['ticket_buckets'], 'paid_eur')), 0.01);
        $this->assertSame($r['totals']['completed_orders'], $r['customers']['first_orders'] + $r['customers']['repeat_orders'] + $r['customers']['orders_without_customer']);
        $this->assertStringNotContainsString('@', json_encode($r), 'no customer contact data');
    }

    public function test_one_restaurant_without_promotions_then_with_one(): void
    {
        $owner = $this->owner();
        $restaurant = Restaurant::where('user_id', $owner->id)->orderBy('id')->firstOrFail();
        DB::table('promotion_redemptions')->where('restaurant_id', $restaurant->id)->delete();
        DB::table('promotions')->where('restaurant_id', $restaurant->id)->delete();

        $r = $this->analyse($owner, ['restaurant' => mb_strtoupper($restaurant->name), 'days' => 365]);
        $this->assertCount(1, $r['restaurants']);
        $this->assertSame([], $r['restaurants'][0]['promotions']);
        $this->assertSame(0, $r['restaurants'][0]['promotions_defined']);
        $this->assertNotEmpty($r['restaurants'][0]['top_dishes']);

        $promotion = new Promotion(['name' => 'Quiet lunch', 'kind' => Promotion::PERCENT, 'scope' => Promotion::SCOPE_ORDER, 'value' => 10, 'audience' => Promotion::ALL]);
        $promotion->restaurant_id = $restaurant->id;
        $promotion->status = Promotion::ACTIVE;
        $promotion->save();
        $order = $this->completed([$restaurant->id], 365)->orderBy('id')->first();
        DB::table('promotion_redemptions')->insert([
            'promotion_id' => $promotion->id, 'order_id' => $order->id, 'restaurant_id' => $restaurant->id, 'customer_email' => $order->customer_email,
            'discount' => 2.5, 'eligible_subtotal' => 25, 'first_order' => false, 'served_at' => $order->created_at, 'status' => 'paid',
            'created_at' => $order->created_at, 'updated_at' => $order->created_at,
        ]);

        $p = $this->analyse($owner, ['restaurant' => $restaurant->name, 'days' => 365])['restaurants'][0]['promotions'][0];
        $this->assertSame('Quiet lunch', $p['name']);
        $this->assertSame('live', $p['state']);
        $this->assertSame(1, $p['orders_using_it']);
        $this->assertEqualsWithDelta(2.5, $p['discount_given_eur'], 0.001);
    }

    public function test_the_simulation_recommends_one_supported_offer_with_its_break_even(): void
    {
        $r = $this->analyse($this->owner(), ['days' => 365]);
        $this->assertTrue($r['data_sufficient']);
        $sim = $r['offer_simulation'];
        $this->assertContains($sim['target']['band'], ['lunch', 'dinner']);
        $this->assertNotEmpty($sim['target']['weekdays']);
        $this->assertLessThan(7, count($sim['target']['weekdays']), 'only the weekdays below the average of the service');
        $this->assertSame(1, count(array_filter($sim['candidates'], fn ($c) => $c['recommended'])));
        foreach ($sim['candidates'] as $c) {
            $this->assertContains($c['setup']['kind'], Promotion::KINDS);
            $this->assertContains($c['setup']['scope'], Promotion::SCOPES);
            $this->assertGreaterThanOrEqual(0, $c['break_even_extra_orders_pct']);
        }
        $this->assertStringContainsString('not a forecast', $sim['limits']);
    }

    public function test_anomalies_are_reported_and_do_not_distort_the_averages(): void
    {
        $owner = $this->owner();
        $ids = Restaurant::where('user_id', $owner->id)->pluck('id')->all();
        $before = $this->analyse($owner, ['days' => 365]);
        [$free, $odd] = $this->completed($ids, 365)->whereNull('subtotal')->orderBy('id')->limit(2)->get()->all();
        DB::table('orders')->where('id', $free->id)->update(['price' => 0]);
        DB::table('orders')->where('id', $odd->id)->update(['subtotal' => $odd->price + 7, 'discount' => 1]);

        $after = $this->analyse($owner, ['days' => 365]);

        $this->assertSame(1, $after['audit']['completed_orders_excluded_price_missing_or_not_positive']);
        $this->assertSame($before['audit']['orders_where_subtotal_minus_discount_differs_from_price'] + 1, $after['audit']['orders_where_subtotal_minus_discount_differs_from_price']);
        $this->assertSame($before['totals']['completed_orders'] - 1, $after['totals']['completed_orders']);
        $this->assertEqualsWithDelta($before['totals']['paid_eur'] - $free->price, $after['totals']['paid_eur'], 0.01);
    }

    public function test_an_owner_with_no_orders_gets_no_recommendation(): void
    {
        $owner = $this->owner();
        DB::table('orders')->whereIn('restaurant_id', Restaurant::where('user_id', $owner->id)->pluck('id'))->update(['status' => Order::FAILED]);

        $r = $this->analyse($owner);

        $this->assertFalse($r['data_sufficient']);
        $this->assertNull($r['offer_simulation']);
        $this->assertSame(365, $r['period']['days'], 'widened before giving up');
    }

    public function test_the_scope_comes_from_the_account_and_never_from_the_input(): void
    {
        $owner = $this->owner();
        $other = Restaurant::whereNotNull('user_id')->where('user_id', '<>', $owner->id)->firstOrFail();
        [$text, $error] = (new RevenueOpportunitiesTool)->execute(['restaurant' => $other->name], $this->actor($owner));
        $this->assertTrue($error);
        $this->assertStringContainsString('No restaurant of this account', $text);

        $admin = User::where('email', config('demo.accounts.admin.email'))->firstOrFail();
        foreach ([Actor::guest(), $this->actor($admin), Actor::of($admin->id, Actor::PARTNER)] as $actor) {
            [, $error] = (new RevenueOpportunitiesTool)->execute([], $actor);
            $this->assertTrue($error);
        }
    }

    public function test_only_the_restaurateur_is_offered_the_tool_and_the_answer_shape(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('The prompt documents the views from the PostgreSQL catalog.');
        }
        $llm = new FakeLlmClient([LlmTurn::toolCall(RevenueOpportunitiesTool::NAME, [], 't1'), LlmTurn::text('Raccomando …')]);
        $events = [];
        $result = (new AgentRunner($llm))->run($this->actor($this->owner()), [], 'Come aumento il fatturato?', function (array $e) use (&$events) {
            $events[] = $e;
        });
        $this->assertContains(RevenueOpportunitiesTool::NAME, array_column($llm->requests[0]->tools, 'name'));
        $this->assertSame(1, $result->gotData);
        $this->assertNotEmpty(array_filter($events, fn ($e) => $e['type'] === 'query'), 'the server statements are traced');

        $admin = new FakeLlmClient([LlmTurn::text('ok')]);
        (new AgentRunner($admin))->run($this->actor(User::where('email', config('demo.accounts.admin.email'))->firstOrFail()), [], 'ciao', fn () => null);
        $this->assertNotContains(RevenueOpportunitiesTool::NAME, array_column($admin->requests[0]->tools, 'name'));

        $rules = (new PromptBuilder)->stable($this->actor($this->owner()));
        foreach ([RevenueOpportunitiesTool::NAME, 'I recommend', 'Why this best balances the competing needs:', 'Evidence from the data:', 'Raccomando', 'RECORDED', 'SIMULATED', 'overrides the 130-token target', 'correlated EXISTS', 'An English question gets an English answer'] as $needle) {
            $this->assertStringContainsString($needle, $rules);
        }
    }
}
