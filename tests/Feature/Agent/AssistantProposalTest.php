<?php

namespace Tests\Feature\Agent;

use App\Agent\AgentRunner;
use App\Agent\Llm\FakeLlmClient;
use App\Agent\Llm\LlmTurn;
use App\Agent\Proposal\ProposalResolver;
use App\Restaurant;
use Illuminate\Support\Facades\DB;

/**
 * Phases 5 and 6 (server side): the order proposal. The model gives ids and quantities; names, prices, allergens and warnings come from the database.
 *
 * @group pgsql
 */
class AssistantProposalTest extends AgentTestCase
{
    /** @return array{0: int, 1: list<int>} a restaurant that accepts orders and two of its orderable dishes */
    private function menu(): array
    {
        $rows = DB::select("SELECT p.restaurant_id, p.id FROM plates p JOIN restaurants r ON r.id = p.restaurant_id
            WHERE p.deleted_at IS NULL AND p.availability = 'available' AND p.available_from_month IS NULL AND r.accepting_orders ORDER BY p.restaurant_id, p.id");
        $by = [];
        foreach ($rows as $r) {
            $by[$r->restaurant_id][] = (int) $r->id;
        }
        foreach ($by as $restaurant => $ids) {
            if (count($ids) >= 3) {
                return [(int) $restaurant, array_slice($ids, 0, 3)];
            }
        }
        $this->fail('no restaurant with 3 plain orderable dishes in the test data');
    }

    private function resolve(array $input): array
    {
        return (new ProposalResolver)->resolve($input);
    }

    public function test_a_valid_proposal_is_rebuilt_from_the_database(): void
    {
        [$restaurant, [$a, $b]] = $this->menu();
        ['proposal' => $p, 'error' => $error] = $this->resolve(['restaurant_id' => $restaurant, 'lines' => [['plate_id' => $a, 'quantity' => 2], ['plate_id' => $b, 'quantity' => 1]], 'budget_eur' => 1000, 'rationale' => 'tasty']);
        $this->assertNull($error);
        $row = Restaurant::findOrFail($restaurant);
        $this->assertSame($row->name, $p['restaurant']['name']);
        $this->assertSame($row->slug, $p['restaurant']['slug']);
        $prices = DB::table('plates')->whereIn('id', [$a, $b])->pluck('price', 'id');
        $this->assertEqualsWithDelta(2 * $prices[$a] + $prices[$b], $p['subtotal'], 0.001);
        $this->assertSame($p['subtotal'], $p['estimated_total']);
        $this->assertTrue($p['indicative']);
        $this->assertTrue($p['within_budget']);
        $this->assertSame([$a, $b], array_column($p['lines'], 'plate_id'));
        $this->assertSame(DB::table('plates')->where('id', $a)->value('name'), $p['lines'][0]['name']);
        $this->assertSame('tasty', $p['rationale']);
    }

    public function test_the_prices_and_names_of_the_model_are_ignored(): void
    {
        [$restaurant, [$a]] = $this->menu();
        $p = $this->resolve(['restaurant_id' => $restaurant, 'lines' => [['plate_id' => $a, 'quantity' => 1, 'unit_price' => 0.01, 'name' => 'Free lunch']], 'price' => 0, 'rationale' => ''])['proposal'];
        $this->assertNotSame(0.01, $p['lines'][0]['unit_price']);
        $this->assertNotSame('Free lunch', $p['lines'][0]['name']);
    }

    public function test_every_broken_proposal_gets_a_message_the_model_can_use(): void
    {
        [$restaurant, [$a, $b]] = $this->menu();
        $otherRestaurant = (int) DB::table('restaurants')->where('id', '<>', $restaurant)->value('id');
        $otherPlate = (int) DB::table('plates')->where('restaurant_id', $otherRestaurant)->whereNull('deleted_at')->value('id');
        $cases = [
            'no restaurant' => [[], 'required'],
            'unknown restaurant' => [['restaurant_id' => 99999999, 'lines' => [['plate_id' => $a, 'quantity' => 1]]], 'does not exist'],
            'no lines' => [['restaurant_id' => $restaurant, 'lines' => []], 'required'],
            'zero quantity' => [['restaurant_id' => $restaurant, 'lines' => [['plate_id' => $a, 'quantity' => 0]]], 'between 1 and'],
            'huge quantity' => [['restaurant_id' => $restaurant, 'lines' => [['plate_id' => $a, 'quantity' => 500]]], 'between 1 and'],
            'string ids' => [['restaurant_id' => (string) $restaurant, 'lines' => [['plate_id' => $a, 'quantity' => 1]]], 'required'],
            'two restaurants' => [['restaurant_id' => $restaurant, 'lines' => [['plate_id' => $a, 'quantity' => 1], ['plate_id' => $otherPlate, 'quantity' => 1]]], 'one restaurant per order'],
            'unknown dish' => [['restaurant_id' => $restaurant, 'lines' => [['plate_id' => 99999999, 'quantity' => 1]]], 'does not belong'],
            'too many portions' => [['restaurant_id' => $restaurant, 'lines' => [['plate_id' => $a, 'quantity' => 20], ['plate_id' => $b, 'quantity' => 20], ['plate_id' => $a + 100000, 'quantity' => 20], ['plate_id' => $a + 100001, 'quantity' => 20], ['plate_id' => $a + 100002, 'quantity' => 20], ['plate_id' => $a + 100003, 'quantity' => 20]]], 'portions'],
        ];
        foreach ($cases as $name => [$input, $expected]) {
            $result = $this->resolve($input);
            $this->assertNull($result['proposal'], $name);
            $this->assertStringContainsString($expected, (string) $result['error'], $name);
        }
    }

    public function test_a_dish_that_is_sold_out_or_out_of_season_is_refused(): void
    {
        [$restaurant, [$a]] = $this->menu();
        DB::table('plates')->where('id', $a)->update(['availability' => 'sold_out']);
        try {
            $this->assertStringContainsString('cannot be ordered', (string) $this->resolve(['restaurant_id' => $restaurant, 'lines' => [['plate_id' => $a, 'quantity' => 1]]])['error']);
        } finally {
            DB::table('plates')->where('id', $a)->update(['availability' => 'available']);
        }
        $month = (int) now('Europe/Zurich')->month;
        $next = $month % 12 + 1;
        DB::table('plates')->where('id', $a)->update(['available_from_month' => $next, 'available_to_month' => $next]);
        try {
            $this->assertStringContainsString('cannot be ordered', (string) $this->resolve(['restaurant_id' => $restaurant, 'lines' => [['plate_id' => $a, 'quantity' => 1]]])['error']);
        } finally {
            DB::table('plates')->where('id', $a)->update(['available_from_month' => null, 'available_to_month' => null]);
        }
    }

    public function test_a_restaurant_that_stops_orders_is_refused(): void
    {
        [$restaurant, [$a]] = $this->menu();
        DB::table('restaurants')->where('id', $restaurant)->update(['accepting_orders' => false]);
        try {
            $this->assertStringContainsString('not accepting', (string) $this->resolve(['restaurant_id' => $restaurant, 'lines' => [['plate_id' => $a, 'quantity' => 1]]])['error']);
        } finally {
            DB::table('restaurants')->where('id', $restaurant)->update(['accepting_orders' => true]);
        }
    }

    public function test_the_card_carries_what_the_restaurant_declared_about_allergens_never_a_guarantee(): void
    {
        [$restaurant, $ids] = $this->menu();
        $p = $this->resolve(['restaurant_id' => $restaurant, 'lines' => array_map(fn ($id) => ['plate_id' => $id, 'quantity' => 1], $ids), 'rationale' => ''])['proposal'];
        foreach ($p['lines'] as $line) {
            $this->assertIsArray($line['contains']);
            $this->assertIsBool($line['undeclared']);
        }
        // undeclared dishes are flagged, not called safe
        $warned = array_column(array_filter($p['warnings'], fn ($w) => $w['code'] === 'allergens_not_declared'), 'plate_id');
        $undeclared = array_column(array_filter($p['lines'], fn ($l) => $l['undeclared']), 'plate_id');
        sort($warned);
        sort($undeclared);
        $this->assertSame($undeclared, $warned);
    }

    public function test_a_dish_declared_to_contain_an_allergen_says_so_on_the_card(): void
    {
        $row = $this->ask("SELECT s.plate_id, s.allergen_code, p.restaurant_id FROM plate_allergen_safety s JOIN plates p ON p.id = s.plate_id
            JOIN restaurants r ON r.id = p.restaurant_id WHERE s.status = 'contains' AND p.orderable AND r.accepting_orders LIMIT 1", $this->guest())->rows[0] ?? null;
        $this->assertNotNull($row, 'the test data has dishes that contain an allergen');
        [$plate, $allergen, $restaurant] = [(int) $row[0], $row[1], (int) $row[2]];
        $p = $this->resolve(['restaurant_id' => $restaurant, 'lines' => [['plate_id' => $plate, 'quantity' => 1]], 'rationale' => ''])['proposal'];
        $this->assertContains($allergen, $p['lines'][0]['contains']);
    }

    public function test_the_minimum_order_and_the_budget_are_reported(): void
    {
        [$restaurant, [$a]] = $this->menu();
        DB::table('restaurants')->where('id', $restaurant)->update(['min_order' => 9999]);
        try {
            $p = $this->resolve(['restaurant_id' => $restaurant, 'lines' => [['plate_id' => $a, 'quantity' => 1]], 'budget_eur' => 0.5, 'rationale' => ''])['proposal'];
        } finally {
            DB::table('restaurants')->where('id', $restaurant)->update(['min_order' => null]);
        }
        $this->assertFalse($p['within_budget']);
        $this->assertContains('min_order_not_reached', array_column($p['warnings'], 'code'));
    }

    public function test_the_runner_shows_the_card_once_validated_and_tells_the_model_about_mistakes(): void
    {
        [$restaurant, [$a, $b]] = $this->menu();
        $llm = new FakeLlmClient([
            LlmTurn::toolCall('propose_order', ['restaurant_id' => $restaurant, 'lines' => [['plate_id' => 99999999, 'quantity' => 1]], 'rationale' => 'bad']),
            LlmTurn::toolCall('propose_order', ['restaurant_id' => $restaurant, 'lines' => [['plate_id' => $a, 'quantity' => 1], ['plate_id' => $b, 'quantity' => 1]], 'rationale' => 'good']),
            LlmTurn::text('Here is a lunch for you.'),
        ]);
        $events = [];
        $result = (new AgentRunner($llm))->run($this->guest(), [], 'something for lunch', function ($e) use (&$events) {
            $events[] = $e;
        });
        $this->assertNull($result->error);
        $this->assertSame('good', $result->proposal['rationale']);
        $proposals = array_values(array_filter($events, fn ($e) => $e['type'] === 'proposal'));
        $this->assertCount(1, $proposals);
        $this->assertSame($restaurant, $proposals[0]['proposal']['restaurant']['id']);
        $messages = $llm->requests[1]->messages;
        $first = end($messages)['content'][0];
        $this->assertTrue($first['is_error']);
        $this->assertStringContainsString('does not belong', $first['content']);
    }
}
