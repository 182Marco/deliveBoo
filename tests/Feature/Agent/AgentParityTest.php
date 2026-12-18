<?php

namespace Tests\Feature\Agent;

use App\Allergen;
use App\Analytics\OrderMetrics;
use App\Plate;
use App\Promotion;
use App\Restaurant;
use App\Restaurants\OpeningSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Verification 3 (.claude/plans/PIANO_ASSISTENTE_AI.md, M.3): every business rule that exists twice, in Laravel and in SQL, gives the same
 * answer on the same data. If one of these fails, a rule changed on one side only: fix the twin, do not weaken the test.
 *
 * @group pgsql
 */
class AgentParityTest extends AgentTestCase
{
    private function agent(string $sql, array $bindings = []): array
    {
        return DB::connection('pgsql_agent')->select($sql, $bindings);
    }

    public function test_season_rule_matches_plate_is_orderable_for_every_combination(): void
    {
        $values = [null, ...range(1, 12)];
        $checked = 0;
        foreach ($values as $from) {
            foreach ($values as $to) {
                $plate = new Plate(['availability' => Plate::AVAILABLE]);
                $plate->available_from_month = $from;
                $plate->available_to_month = $to;
                for ($month = 1; $month <= 12; $month++) {
                    $sql = $this->agent('SELECT agent.season_ok(?::int, ?::int, ?::int) AS ok', [$from, $to, $month])[0]->ok;
                    $this->assertSame($plate->isOrderable($month), (bool) $sql, "from={$from} to={$to} month={$month}");
                    $checked++;
                }
            }
        }
        $this->assertSame(13 * 13 * 12, $checked);
    }

    public function test_the_orderable_column_matches_the_orderable_scope_for_every_plate(): void
    {
        $expected = Plate::query()->orderable()->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all();
        $actual = array_map(fn ($r) => (int) $r->id, $this->agent('SELECT id FROM agent.plates WHERE orderable ORDER BY id'));
        $this->assertSame($expected, $actual);
        $this->assertNotEmpty($expected);
        // and the ones that are not orderable are exactly the rest of the visible plates
        $this->assertSame(Plate::query()->count(), count($this->agent('SELECT id FROM agent.plates')));
    }

    public function test_allergen_safety_matches_free_from_for_every_plate_and_allergen(): void
    {
        $codes = Allergen::orderBy('id')->pluck('code', 'id');
        $this->assertNotEmpty($codes);
        $statuses = [];
        foreach ($this->agent('SELECT plate_id, allergen_code, status FROM agent.plate_allergen_safety') as $r) {
            $statuses[$r->allergen_code][(int) $r->plate_id] = $r->status;
        }
        $seen = [];
        foreach ($codes as $code) {
            $free = Plate::query()->freeFrom([$code])->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all();
            $sqlFree = array_keys(array_filter($statuses[$code] ?? [], fn ($s) => $s === 'free_declared'));
            sort($sqlFree);
            $this->assertSame($free, $sqlFree, "allergen {$code}");
            $seen += array_count_values($statuses[$code] ?? []);
        }
        // every state is reachable on the test data, otherwise this test would prove less than it seems
        foreach (['free_declared', 'contains', 'not_determinable'] as $state) {
            $this->assertArrayHasKey($state, $seen);
        }
    }

    public function test_free_from_several_allergens_is_all_of_them(): void
    {
        $codes = Allergen::orderBy('id')->pluck('code')->all();
        $combos = [[$codes[0], $codes[1]], [$codes[1], $codes[2], $codes[3]], array_slice($codes, 0, 5)];
        foreach ($combos as $set) {
            $laravel = Plate::query()->freeFrom($set)->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all();
            $in = implode(',', array_map(fn ($c) => "'".$c."'", $set));
            $rows = $this->agent("SELECT plate_id FROM agent.plate_allergen_safety WHERE allergen_code IN ({$in}) GROUP BY plate_id HAVING count(*) = ".count($set)." AND bool_and(status = 'free_declared') ORDER BY plate_id");
            $this->assertSame($laravel, array_map(fn ($r) => (int) $r->plate_id, $rows), implode(',', $set));
        }
    }

    public function test_diets_are_the_stated_yes_only(): void
    {
        $code = DB::table('dietary_tags')->orderBy('id')->value('code');
        $laravel = Plate::query()->withDiet([$code])->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all();
        $rows = $this->agent("SELECT x.plate_id FROM agent.plate_dietary_tags x JOIN agent.dietary_tags d ON d.id = x.dietary_tag_id WHERE d.code = ? AND x.status = 'yes' ORDER BY 1", [$code]);
        $this->assertSame($laravel, array_map(fn ($r) => (int) $r->plate_id, $rows));
    }

    public function test_opening_hours_match_the_opening_schedule_across_a_week_and_both_clock_changes(): void
    {
        $zone = Restaurant::TIMEZONE;
        $moments = [];
        foreach (['2026-11-23', '2026-03-29', '2026-10-25'] as $start) {
            $t = CarbonImmutable::parse($start, $zone)->subDay();
            for ($i = 0; $i < 9 * 24 * 60 / 29; $i++) {
                $moments[] = $t->addMinutes($i * 29);
            }
        }
        $restaurants = Restaurant::with('openingHours')->orderBy('id')->get();
        $withHours = 0;
        foreach ($restaurants as $restaurant) {
            $schedule = OpeningSchedule::of($restaurant);
            $withHours += $schedule->hasHours() ? 1 : 0;
            // plus the exact opening and closing minutes (and the minute before and after)
            $edges = [];
            foreach ($restaurant->openingHours as $h) {
                foreach ([$h->opens_at, $h->closes_at] as $time) {
                    $base = CarbonImmutable::parse('2026-11-23', $zone)->startOfDay()->addDays((int) $h->weekday)->setTimeFromTimeString($time);
                    foreach ([-60, 0, 60] as $s) {
                        $edges[] = $base->addSeconds($s);
                    }
                }
            }
            $all = [...$moments, ...$edges];
            $array = '{'.implode(',', array_map(fn ($m) => '"'.$m->utc()->format('Y-m-d H:i:sP').'"', $all)).'}';
            $rows = $this->agent('SELECT t, agent.open_at(?, t) AS o FROM unnest(?::timestamptz[]) WITH ORDINALITY AS u(t, n) ORDER BY n', [$restaurant->id, $array]);
            $this->assertCount(count($all), $rows);
            foreach ($rows as $i => $row) {
                $this->assertSame($schedule->isOpenAt($all[$i]), (bool) $row->o, "restaurant {$restaurant->id} at ".$all[$i]->toIso8601String());
            }
        }
        $this->assertGreaterThan(0, $withHours, 'no restaurant with hours: the test would prove nothing');
    }

    public function test_outcome_matches_order_metrics_for_every_order(): void
    {
        $m = fn (string $rule) => DB::table('orders as o')->whereRaw($rule)->count();
        $byOutcome = collect($this->agent('SELECT outcome, count(*) n FROM agent.biz_orders GROUP BY 1', []))->pluck('n', 'outcome');
        // as admin: biz_orders needs an identity, so count through the executor
        $admin = $this->actor($this->userWithRole('admin'));
        $res = $this->ask('SELECT outcome, count(*) FROM biz_orders GROUP BY 1', $admin);
        $by = collect($res->rows)->mapWithKeys(fn ($r) => [$r[0] => (int) $r[1]]);
        unset($byOutcome);
        $this->assertSame($m(OrderMetrics::COMPLETED), $by['completed'] ?? 0);
        $this->assertSame($m(OrderMetrics::IN_PROGRESS), $by['in_progress'] ?? 0);
        $this->assertSame($m(OrderMetrics::CANCELLED), $by['cancelled'] ?? 0);
        $this->assertSame($m(OrderMetrics::FAILED), $by['failed'] ?? 0);
        $this->assertSame(DB::table('orders')->count(), $by->sum());
        // gross = completed + in progress
        $this->assertSame($m(OrderMetrics::GROSS), ($by['completed'] ?? 0) + ($by['in_progress'] ?? 0));
    }

    public function test_the_local_calendar_columns_use_the_zurich_clock(): void
    {
        $admin = $this->actor($this->userWithRole('admin'));
        $rows = $this->ask('SELECT id, created_at, local_date, local_hour, local_weekday FROM biz_orders ORDER BY id LIMIT 300', $admin)->rows;
        $this->assertNotEmpty($rows);
        foreach ($rows as [$id, $created, $date, $hour, $weekday]) {
            $local = CarbonImmutable::parse($created, 'UTC')->setTimezone(Restaurant::TIMEZONE);
            $this->assertSame($local->format('Y-m-d'), substr((string) $date, 0, 10), "order {$id}");
            $this->assertSame((int) $local->format('G'), (int) $hour, "order {$id}");
            $this->assertSame((int) $local->dayOfWeekIso - 1, (int) $weekday, "order {$id}");
        }
    }

    /** one promotion in every situation that matters, committed (the agent connection is another connection), removed afterwards */
    private function withPromotions(callable $test): void
    {
        $rid = (int) DB::table('restaurants')->orderBy('id')->value('id');
        $now = CarbonImmutable::now('UTC');
        $base = ['restaurant_id' => $rid, 'kind' => 'percent', 'scope' => 'order', 'value' => 10, 'created_at' => $now, 'updated_at' => $now];
        $cases = [
            'draft' => ['status' => 'draft'],
            'paused' => ['status' => 'paused'],
            'live no dates' => ['status' => 'active'],
            'live in window' => ['status' => 'active', 'starts_at' => $now->subDay(), 'ends_at' => $now->addDay()],
            'scheduled' => ['status' => 'active', 'starts_at' => $now->addHour()],
            'expired' => ['status' => 'active', 'ends_at' => $now->subMinute()],
            'ends soon' => ['status' => 'active', 'ends_at' => $now->addMinutes(5)],
            'exhausted by uses' => ['status' => 'active', 'max_redemptions' => 5, 'redemptions_count' => 5],
            'not yet exhausted' => ['status' => 'active', 'max_redemptions' => 5, 'redemptions_count' => 4],
            'exhausted by budget' => ['status' => 'active', 'budget' => 100, 'discount_total' => 100],
            'budget left' => ['status' => 'active', 'budget' => 100, 'discount_total' => 99.99],
            'for new customers' => ['status' => 'active', 'audience' => 'new'],
            'deleted' => ['status' => 'active', 'deleted_at' => $now],
        ];
        $ids = [];
        try {
            foreach ($cases as $name => $extra) {
                $ids[$name] = DB::table('promotions')->insertGetId($base + ['name' => "agent-parity {$name}"] + $extra);
            }
            $test($ids);
        } finally {
            DB::table('promotions')->whereIn('id', array_values($ids))->delete();
        }
    }

    public function test_public_promotions_are_the_ones_live_now_for_everybody(): void
    {
        $this->withPromotions(function (array $ids) {
            $now = CarbonImmutable::now('UTC');
            $laravel = Promotion::query()->liveAt($now)->where('audience', 'all')->pluck('id')->map(fn ($v) => (int) $v)->sort()->values()->all();
            $sql = array_map(fn ($r) => (int) $r->id, $this->agent('SELECT id FROM agent.promotions ORDER BY id'));
            $this->assertSame($laravel, $sql);
            $live = array_map(fn ($n) => $ids[$n], ['live no dates', 'live in window', 'ends soon', 'not yet exhausted', 'budget left']);
            $this->assertEqualsCanonicalizing($live, $sql);
        });
    }

    public function test_the_promotion_state_matches_the_model_for_every_promotion(): void
    {
        $this->withPromotions(function (array $ids) {
            $now = CarbonImmutable::now('UTC');
            $admin = $this->actor($this->userWithRole('admin'));
            $rows = $this->ask('SELECT id, state FROM biz_promotions ORDER BY id', $admin)->rows;
            $this->assertGreaterThanOrEqual(count($ids) - 1, count($rows));   // the deleted one is not there
            $states = [];
            foreach ($rows as [$id, $state]) {
                $this->assertSame(Promotion::findOrFail($id)->state($now), $state, "promotion {$id}");
                $states[$state] = true;
            }
            foreach (['draft', 'paused', 'live', 'scheduled', 'expired', 'exhausted'] as $state) {
                $this->assertArrayHasKey($state, $states);
            }
        });
    }

    public function test_a_restaurateur_sees_only_the_promotions_of_their_restaurants(): void
    {
        $this->withPromotions(function (array $ids) {
            $rid = (int) DB::table('restaurants')->orderBy('id')->value('id');
            $owner = (int) DB::table('restaurants')->where('id', $rid)->value('user_id');
            $other = $this->ownerWithOrders($owner);
            $this->assertSame(0, $this->rows("SELECT * FROM biz_promotions WHERE restaurant_id = {$rid}", $this->actor($other)));
            $mine = $this->rows("SELECT * FROM biz_promotions WHERE restaurant_id = {$rid}", $this->actor($owner));
            $this->assertSame(count($ids) - 1, $mine);
        });
    }
}
