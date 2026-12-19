<?php

namespace App\Demo;

use App\Order;
use App\Reviews\RestaurantRating;
use App\User;
use Carbon\CarbonImmutable;
use Database\Seeders\CustomerProfilesSeeder;
use Database\Seeders\DemoOwnerHistorySeeder;
use Database\Seeders\OrderHistorySeeder;
use Database\Seeders\ReviewsSeeder;
use Database\Seeders\Support\Rng;
use Database\Seeders\Support\ReviewWriter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

// The generator of the live days (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §9.5): the history written at install
// never changes; every run writes the orders, new customers, reviews and replies of the days missing up
// to now, with the same demand as the seeders (segments, seasons, weekdays, opening hours, stories).
//
// Unit = (demo restaurant, day of Zurich), Rng "live:<restaurant>:<date>". What a day contains depends only
// on the catalog, the configuration and the orders BEFORE that day, so one run over ten days gives the same
// rows as ten daily runs or a hundred hourly ones (DemoContinuationTest). Every row has a deterministic
// demo_key ("live:…"), so a row written by an earlier run is never written twice. Statuses, deliveries,
// reviews and replies are pure functions of (row, now): a later run only moves them forward.
// Only demo restaurants, demo dishes and demo customers take part: what visitors create is never used.
final class Continuation
{
    public const KEY_PREFIX = 'live:';
    // last day of Zurich whose orders are complete
    public const HORIZON = 'horizon:orders';

    private const WINDOW_DAYS = 180;
    private const RETURNING = 0.75;
    // a returning customer counts less every month since the last order (customers drift away)
    private const DECAY_PER_MONTH = 0.8;
    private const FAILED = 0.025;
    private const CANCELLED = 0.045;
    // the seeders' orders still on their way at install: closed after this many minutes
    private const SEEDED_DELIVERY_MINUTES = 45;
    // inappropriate reviews for the moderation demo: about one every 60 days in one Romiti place out of five
    private const FLAG_CHANCE = 1 / 90;

    private array $profile;
    private array $restaurants = [];
    private array $plates = [];
    private array $window = [];
    private array $pools = [];
    private ?array $mario = null;
    private ?ReviewWriter $writer = null;
    private array $touched = [];
    private array $counts = ['days' => 0, 'orders' => 0, 'customers' => 0, 'reviews' => 0, 'replies' => 0, 'closed' => 0];

    public function __construct(private Timeline $timeline, string $profile)
    {
        $this->profile = config("seeding.profiles.{$profile}") ?? throw new \InvalidArgumentException("Unknown seeding profile \"{$profile}\".");
    }

    /** the generator of the installed demo, null when the database is not one */
    public static function forInstalled(): ?self
    {
        $install = DemoState::install();
        $timeline = Timeline::current();
        if (($install['status'] ?? null) !== DemoGuard::INSTALLED || ! $timeline) {
            return null;
        }

        return new self($timeline, $install['profile'] ?? config('seeding.profile'));
    }

    /**
     * Generates every missing day up to $now (the current day only up to $now), at most $maxDays whole
     * days and until $deadline (microtime) passes, then moves statuses, reviews and replies to $now.
     *
     * @return array<string, int> counts of what was written
     */
    public function run(CarbonImmutable $now, ?int $maxDays = null, ?float $deadline = null): array
    {
        $now = $now->utc();
        $today = Timeline::day($now);
        $horizon = DemoState::get(self::HORIZON) ?? $this->timeline->asOf->toDateString();
        $days = $horizon < $today ? Timeline::days(Timeline::date($horizon)->addDay(), $today) : [];
        if ($maxDays !== null) {
            // the rest at the next run: the horizon says where to continue
            $days = array_slice($days, 0, $maxDays);
        }

        if ($days) {
            $this->load(Timeline::startOfDay($days[0]), $now);
            foreach ($days as $day) {
                DB::transaction(fn () => $this->generateDay($day, $now));
                $this->counts['days']++;
                if ($day < $today) {
                    DemoState::put(self::HORIZON, $day);
                }
                if ($deadline !== null && microtime(true) > $deadline) {
                    break;
                }
            }
        }

        $since = Timeline::startOfDay($horizon)->subDays(3);
        DB::transaction(function () use ($now, $since) {
            $this->closeOrders($now);
            $this->reviews($now, $since);
            $this->replies($now, $since);
        });
        foreach (array_keys($this->touched) as $restaurantId) {
            RestaurantRating::refresh($restaurantId);
        }

        return $this->counts;
    }

    // ---------------------------------------------------------------- catalog and memory

    private function load(CarbonImmutable $from, CarbonImmutable $now): void
    {
        $owner = strtolower((string) config('demo.accounts.restaurateur.email'));
        $rows = DB::table('restaurants as r')->join('users as u', 'u.id', '=', 'r.user_id')
            ->whereNotNull('r.demo_key')->where(fn ($q) => $q->whereNull('r.accepting_orders')->orWhere('r.accepting_orders', true))
            ->orderBy('r.name')->get(['r.id', 'r.name', 'r.segment', 'r.city', 'r.prep_minutes', 'u.email']);
        $hours = DB::table('opening_hours')->whereIn('restaurant_id', $rows->pluck('id'))->orderBy('weekday')->orderBy('opens_at')->get()->groupBy('restaurant_id');
        $plates = DB::table('plates')->whereIn('restaurant_id', $rows->pluck('id'))->whereNotNull('demo_key')->whereNull('deleted_at')
            ->where('availability', \App\Plate::AVAILABLE)->orderBy('name')
            ->get(['id', 'restaurant_id', 'name', 'slug', 'price', 'course', 'available_from_month as from', 'available_to_month as to'])
            ->groupBy('restaurant_id');

        $romiti = 0;
        foreach ($rows as $row) {
            if (! isset($plates[$row->id])) {
                continue;
            }
            $windows = [];
            foreach ($hours[$row->id] ?? [] as $h) {
                $windows[(int) $h->weekday][] = [DemoOwnerHistorySeeder::minutes($h->opens_at), DemoOwnerHistorySeeder::minutes($h->closes_at)];
            }
            $isRomiti = strtolower($row->email) === $owner;
            $this->restaurants[$row->id] = [
                'id' => (int) $row->id,
                'name' => $row->name,
                'segment' => $row->segment ?: 'budget',
                'city' => $row->city ?: 'Zürich',
                'prep' => (int) ($row->prep_minutes ?: 20),
                'hours' => $windows ?: array_fill(0, 7, [[660, 1380]]),
                'romiti' => $isRomiti,
                'index' => $isRomiti ? $romiti++ : null,
                'hash' => substr(sha1($row->name), 0, 12),
            ];
            $this->plates[$row->id] = $plates[$row->id]->all();
        }

        // the city pools of the demo owner's history, and the synthetic customers of the other places
        $romitiPlaces = array_filter($this->restaurants, fn ($r) => $r['romiti']);
        $this->pools['zones'] = isset($this->profile['owner_history']) ? DemoOwnerHistorySeeder::zones(array_values($romitiPlaces), $this->profile['owner_history']) : [];
        $this->pools['synthetic'] = OrderHistorySeeder::customers($this->profile['customers']);
        $this->pools['syntheticWeights'] = array_map(fn ($i) => 1 / (1 + $i / 8), array_keys($this->pools['synthetic']));

        // who ordered where in the last WINDOW_DAYS (paid orders), oldest first: the sliding memory of the generator
        foreach (array_chunk(array_keys($this->restaurants), 200) as $ids) {
            DB::table('orders')->whereIn('restaurant_id', $ids)->where('status', Order::PAID)
                ->where('created_at', '>=', $from->subDays(self::WINDOW_DAYS)->toDateTimeString())
                ->orderBy('created_at')->orderBy('id')
                ->select(['restaurant_id', 'customer_email', 'user_id', 'customer_name', 'customer_lastName', 'customer_phone', 'customer_address', 'created_at'])
                ->chunk(5000, function ($orders) {
                    foreach ($orders as $o) {
                        $this->remember((int) $o->restaurant_id, (array) $o + ['ts' => strtotime($o->created_at.' UTC')]);
                    }
                });
        }

        $this->mario = $this->marioPlan($from);
    }

    private function remember(int $restaurantId, array $order): void
    {
        // Mario's orders come from marioDay only: counted among the returning customers of a place, the generator would add orders in his name that his own habits (read from the database) cannot reproduce
        if (strtolower((string) $order['customer_email']) === strtolower((string) config('demo.accounts.customer.email'))) {
            return;
        }
        $this->window[$restaurantId]['orders'][] = $order;
        $this->window[$restaurantId] += ['head' => 0, 'tail' => 0, 'agg' => []];
    }

    /** customers of a restaurant with orders in [day - WINDOW_DAYS, day): email => [count, last ts, person] */
    private function customersBefore(int $restaurantId, int $dayStart): array
    {
        $w = &$this->window[$restaurantId];
        $w ??= ['orders' => [], 'head' => 0, 'tail' => 0, 'agg' => []];
        while ($w['head'] < count($w['orders']) && $w['orders'][$w['head']]['ts'] < $dayStart) {
            $o = $w['orders'][$w['head']++];
            $email = strtolower($o['customer_email']);
            $w['agg'][$email] = [($w['agg'][$email][0] ?? 0) + 1, $o['ts'], $o];
        }
        $limit = $dayStart - self::WINDOW_DAYS * 86400;
        while ($w['tail'] < $w['head'] && $w['orders'][$w['tail']]['ts'] < $limit) {
            $email = strtolower($w['orders'][$w['tail']++]['customer_email']);
            if (--$w['agg'][$email][0] <= 0) {
                unset($w['agg'][$email]);
            }
        }
        ksort($w['agg']);

        return $w['agg'];
    }

    // ---------------------------------------------------------------- one day

    private function generateDay(string $day, CarbonImmutable $now): void
    {
        $dayStart = Timeline::startOfDay($day);
        $local = Timeline::date($day);
        $orders = [];
        foreach ($this->restaurants as $r) {
            $known = $this->customersBefore($r['id'], $dayStart->timestamp);
            foreach ($this->restaurantDay($r, $local, $known) as $order) {
                $orders[] = $order;
            }
        }
        foreach ($this->marioDay($local) as $order) {
            $orders[] = $order;
        }

        // only what already happened, only what an earlier run did not write
        $orders = array_values(array_filter($orders, fn ($o) => $o['row']['created_at'] <= $now->toDateTimeString()));
        $existing = [];
        foreach (array_chunk(array_map(fn ($o) => $o['row']['demo_key'], $orders), 900) as $keys) {
            $existing += DB::table('orders')->whereIn('demo_key', $keys)->pluck('demo_key')->flip()->all();
        }
        $orders = array_values(array_filter($orders, fn ($o) => ! isset($existing[$o['row']['demo_key']])));
        if (! $orders) {
            return;
        }
        usort($orders, fn ($a, $b) => [$a['row']['created_at'], $a['row']['demo_key']] <=> [$b['row']['created_at'], $b['row']['demo_key']]);

        $users = $this->accounts($orders);
        foreach ($orders as &$o) {
            $o['row']['user_id'] = $users[strtolower($o['row']['customer_email'])] ?? null;
            $o['row'] = $this->status($o['row'], $this->restaurants[$o['row']['restaurant_id']]['prep'] ?? 20, $now);
            unset($o['registered']);
        }
        unset($o);

        OrderHistorySeeder::insert($orders);
        $this->counts['orders'] += count($orders);
        foreach ($orders as $o) {
            if ($o['row']['status'] === Order::PAID) {
                $this->remember($o['row']['restaurant_id'], $o['row'] + ['ts' => strtotime($o['row']['created_at'].' UTC')]);
            }
        }
    }

    /** the orders of one restaurant on one day (all of them, also the ones after now) */
    private function restaurantDay(array $r, CarbonImmutable $local, array $known): array
    {
        $date = $local->toDateString();
        $windows = $r['hours'][$local->dayOfWeekIso - 1] ?? [];
        if (! $windows) {
            return [];
        }
        $rng = new Rng("live:{$r['name']}:{$date}");
        // the demo owner's restaurants are driven by the revenue of the day (orders are added until it is reached, as in the history);
        // the others by an expected number of orders
        $budget = null;
        if ($r['romiti']) {
            $cfg = $this->profile['owner_history']['daily_revenue'];
            $revenue = DemoOwnerHistorySeeder::dayRevenue($r['name'], DemoOwnerHistorySeeder::story($r['name']), $local->toDateString(), 1.0, $cfg, ! empty($r['hours'][$local->dayOfWeekIso - 1]));
            $budget = $revenue > 0 ? $revenue * 1.07 : null;
            $count = $budget === null ? 0 : 400;
        } else {
            $expected = $this->expected($r, $local) * $rng->between(0.8, 1.2);
            $count = (int) floor($expected) + ($rng->chance($expected - floor($expected)) ? 1 : 0);
        }
        $sum = 0.0;
        $menu = array_values(array_filter($this->plates[$r['id']], fn ($p) => DemoOwnerHistorySeeder::inSeason($p, $local->month)));
        if (! $count || ! $menu) {
            return [];
        }
        $food = array_values(array_filter($menu, fn ($p) => ! in_array($p->course, OrderHistorySeeder::DRINK_COURSES, true))) ?: $menu;
        $drinks = array_values(array_filter($menu, fn ($p) => in_array($p->course, OrderHistorySeeder::DRINK_COURSES, true)));
        $popularity = array_map(fn ($p) => 0.15 + (new Rng("live-pop:{$p->slug}"))->float() ** 2.2, $food);
        $fine = in_array($r['segment'], ['premium', 'fine_dining', 'starred'], true);

        $knownEmails = array_keys($known);
        $knownWeights = [];
        foreach ($known as [$n, $last]) {
            $knownWeights[] = $n * self::DECAY_PER_MONTH ** (($local->timestamp - $last) / (30 * 86400));
        }

        $orders = [];
        for ($i = 0; $i < $count; $i++) {
            $person = $knownEmails && $rng->chance(self::RETURNING)
                ? $this->returning($known[$knownEmails[$rng->weighted($knownWeights)]][2])
                : $this->newcomer($r, $rng, $known);
            $minute = DemoOwnerHistorySeeder::orderMinute($rng, $windows);
            $created = $local->addMinutes($minute)->addSeconds($rng->int(0, 59))->utc();

            $lines = [];
            $dishes = $fine ? $rng->int(2, 4) : $rng->int(1, min(3, count($food)));
            for ($try = 0; count($lines) < $dishes && $try < 12; $try++) {
                $p = $food[$rng->weighted($popularity)];
                $lines[$p->id] ??= [$fine && $rng->chance(0.6) ? 2 : ($rng->chance(0.78) ? 1 : $rng->int(2, 3)), (float) $p->price];
            }
            if ($drinks && $rng->chance($fine ? 0.8 : 0.45)) {
                $p = $rng->pick($drinks);
                $lines[$p->id] ??= [$rng->int(1, 2), (float) $p->price];
            }
            $value = array_sum(array_map(fn ($l) => $l[0] * $l[1], $lines));
            if ($budget !== null && $i > 0 && $sum + $value / 2 > $budget) {
                break;
            }
            $sum += $value;
            $x = $rng->float();
            $orders[] = [
                'row' => [
                    'restaurant_id' => $r['id'],
                    'demo_key' => self::KEY_PREFIX."{$r['hash']}:{$date}:{$i}",
                    'price' => round(array_sum(array_map(fn ($l) => $l[0] * $l[1], $lines)), 2),
                    'status' => $x < self::FAILED ? Order::FAILED : Order::PAID,
                    'payment_driver' => 'fake',
                    'transaction_id' => null,
                    'payment_error' => $x < self::FAILED ? 'Do Not Honor' : null,
                    'fulfillment_status' => $x < self::FAILED ? null : ($x < self::CANCELLED ? Order::CANCELLED : Order::RECEIVED),
                    'delivered_at' => null,
                    'customer_name' => $person['name'],
                    'customer_lastName' => $person['last_name'],
                    'customer_email' => $person['email'],
                    'customer_phone' => $person['phone'],
                    'customer_address' => $person['address'],
                    'created_at' => $created->toDateTimeString(),
                    'updated_at' => $created->toDateTimeString(),
                ],
                'lines' => $lines,
                'registered' => $person['registered'],
            ];
            if ($budget !== null && $sum >= $budget) {
                break;
            }
        }

        return $orders;
    }

    /** expected orders of a restaurant that is not the demo owner's on a day, from the same demand as OrderHistorySeeder, never from the history */
    private function expected(array $r, CarbonImmutable $local): float
    {
        $special = match ($local->format('m-d')) {
            '12-24' => 0.6, '12-25' => 0.7, '12-31' => 1.4, '01-01' => 1.5, '02-14' => 1.3, default => 1.0,
        };
        // OrderHistorySeeder: VOLUME orders spread over its window of days
        $total = (OrderHistorySeeder::VOLUME[$r['segment']] ?? 40) * (new Rng("orders:{$r['name']}"))->between(0.3, 1.8) * $this->profile['orders_scale'];

        return $total / max(1, OrderHistorySeeder::windowDays()) * $special;
    }

    private function returning(array $last): array
    {
        return [
            'name' => $last['customer_name'], 'last_name' => $last['customer_lastName'], 'email' => $last['customer_email'],
            'phone' => $last['customer_phone'], 'address' => $last['customer_address'], 'registered' => false,
        ];
    }

    /** somebody new for this place: from the city pool of the demo owner, or a synthetic customer */
    private function newcomer(array $r, Rng $rng, array $known): array
    {
        $zone = $this->pools['zones'][$r['city']] ?? 0;
        if ($r['romiti'] && $zone > 0) {
            $c = null;
            for ($try = 0; $try < 25; $try++) {
                $candidate = DemoOwnerHistorySeeder::poolCustomer("{$r['city']}#".$rng->int(0, $zone - 1));
                $c = $candidate;
                if (! isset($known[strtolower($candidate['email'])])) {
                    break;
                }
            }

            return array_intersect_key($c, array_flip(['name', 'last_name', 'email', 'phone', 'address', 'registered']));
        }
        $c = $this->pools['synthetic'][$rng->weighted($this->pools['syntheticWeights'])];

        return $c + ['registered' => false];
    }

    /** user ids of the day's customers; a registered pool customer seen for the first time gets an account */
    private function accounts(array $orders): array
    {
        $emails = array_values(array_unique(array_map(fn ($o) => strtolower($o['row']['customer_email']), $orders)));
        $ids = [];
        foreach (array_chunk($emails, 900) as $chunk) {
            $ids += DB::table('users')->whereIn(DB::raw('lower(email)'), $chunk)->where('role', User::CUSTOMER)
                ->pluck('id', 'email')->mapWithKeys(fn ($id, $email) => [strtolower($email) => $id])->all();
        }
        $taken = [];
        foreach (array_chunk($emails, 900) as $chunk) {
            $taken += DB::table('users')->whereIn(DB::raw('lower(email)'), $chunk)->pluck('email')
                ->mapWithKeys(fn ($email) => [strtolower($email) => true])->all();
        }

        $password = null;
        $rows = [];
        foreach ($orders as $o) {
            $email = strtolower($o['row']['customer_email']);
            if (! $o['registered'] || isset($taken[$email]) || isset($rows[$email])) {
                continue;
            }
            $password ??= Hash::make(config('seeding.customer_password', 'foodsy-demo'));
            $created = gmdate('Y-m-d H:i:s', strtotime($o['row']['created_at'].' UTC') - (new Rng("hub-signup:{$email}"))->int(5 * 60, 3 * 86400));
            $rows[$email] = [
                'name' => $o['row']['customer_name'], 'last_name' => $o['row']['customer_lastName'], 'email' => $o['row']['customer_email'],
                'demo_key' => DemoKeys::user($email), 'phone' => $o['row']['customer_phone'], 'password' => $password,
                'role' => User::CUSTOMER, 'email_verified_at' => $created, 'created_at' => $created, 'updated_at' => $created,
            ];
        }
        if ($rows) {
            DB::table('users')->insert(array_values($rows));
            $this->counts['customers'] += count($rows);
            $ids += DB::table('users')->whereIn('email', array_column($rows, 'email'))->pluck('id', 'email')
                ->mapWithKeys(fn ($id, $email) => [strtolower($email) => $id])->all();
        }

        return $ids;
    }

    // ---------------------------------------------------------------- Mario Rossi (persona)

    /** @param CarbonImmutable $from first day of this run: his habits are read from the orders before it only (the seeded history counts whole), so a day written in pieces gives the same orders as one written at once */
    private function marioPlan(CarbonImmutable $from): ?array
    {
        $mario = User::where('email', config('demo.accounts.customer.email'))->where('role', User::CUSTOMER)->first();
        if (! $mario) {
            return null;
        }
        $places = CustomerProfilesSeeder::places();
        $places = ['lunch' => array_intersect_key($places['lunch'], $this->restaurants), 'dinner' => array_intersect_key($places['dinner'], $this->restaurants)];
        // every year he adopts one of the demo owner's places in his city (and leaves the one of the year before)
        $romiti = array_values(array_filter($this->restaurants, fn ($r) => $r['romiti'] && str_contains($r['city'], 'Zürich')))
            ?: array_values(array_filter($this->restaurants, fn ($r) => $r['romiti']));
        $ids = array_unique([...array_keys($places['lunch']), ...array_keys($places['dinner']), ...array_column($romiti, 'id')]);
        $menus = CustomerProfilesSeeder::menus($ids, demoOnly: true);
        foreach ($places as &$list) {
            $list = array_intersect_key($list, $menus);
            foreach ($list as $id => &$place) {
                $place['habit'] = count(array_filter($menus[$id]['food'], fn ($p) => $p['habit']));
            }
        }
        unset($list, $place);
        if (! $places['lunch'] || ! $places['dinner']) {
            return null;
        }

        // the dishes he already ordered in each place: he often takes them again
        $favourites = [];
        $byId = [];
        foreach ($menus as $restaurantId => $menu) {
            foreach ($menu['food'] as $p) {
                $byId[$p['id']] = [$restaurantId, $p];
            }
        }
        foreach (DB::table('order_plate')->join('orders', 'orders.id', '=', 'order_plate.order_id')
            ->where('orders.user_id', $mario->id)->where(fn ($q) => $q->where('orders.demo_key', 'not like', self::KEY_PREFIX.'%')->orWhereNull('orders.demo_key')->orWhere('orders.created_at', '<', $from->toDateTimeString()))->orderBy('order_plate.plate_id')->distinct()->pluck('order_plate.plate_id') as $plateId) {
            if (isset($byId[$plateId])) {
                [$restaurantId, $p] = $byId[$plateId];
                $favourites[$restaurantId][$p['id']] = $p;
            }
        }

        return [
            'user' => $mario,
            'places' => $places,
            'menus' => $menus,
            'regulars' => ['lunch' => CustomerProfilesSeeder::regulars($places['lunch'], 2), 'dinner' => CustomerProfilesSeeder::regulars($places['dinner'], 3)],
            'romiti' => array_values(array_filter($romiti, fn ($r) => isset($menus[$r['id']]))),
            'favourites' => $favourites,
            'scale' => (float) ($this->profile['mario_scale'] ?? 1.0),
        ];
    }

    /** the persona of CustomerProfilesSeeder, day by day: lunches near the office, dinners near home */
    private function marioDay(CarbonImmutable $local): array
    {
        if (! $this->mario || CustomerProfilesSeeder::onHoliday(Carbon::parse($local->toDateString()))) {
            return [];
        }
        $m = &$this->mario;
        $date = $local->toDateString();
        $day = Carbon::parse($date, Timeline::TIMEZONE);
        $rng = new Rng("live:mario:{$date}");
        $weekend = $day->isWeekend() || $day->isFriday();
        $meals = [];
        if (! $day->isWeekend() && $rng->chance(CustomerProfilesSeeder::LUNCH_CHANCE * $m['scale'])) {
            $meals[] = 'lunch';
        }
        if ($rng->chance(($weekend ? CustomerProfilesSeeder::DINNER_WEEKEND : CustomerProfilesSeeder::DINNER_WEEKDAY) * $m['scale'])) {
            $meals[] = 'dinner';
        }

        $orders = [];
        foreach ($meals as $meal) {
            $adopted = $m['romiti'] ? $m['romiti'][(($local->year - $this->timeline->epoch->year) * 3) % count($m['romiti'])] : null;
            if ($meal === 'dinner' && $adopted && $rng->chance(0.3)) {
                $r = $adopted;
                $place = ['id' => $r['id'], 'name' => $r['name'], 'prep_minutes' => $r['prep'], 'types' => [], 'km' => 1.0, 'habit' => 1];
            } else {
                $restaurantId = $rng->chance(0.45) ? $rng->pick($m['regulars'][$meal]) : CustomerProfilesSeeder::choose($m['places'][$meal], $day, $rng);
                $place = $m['places'][$meal][$restaurantId];
            }
            $order = CustomerProfilesSeeder::order($m['user'], $meal, $place, $m['menus'][$place['id']], $m['favourites'], $day, $rng);
            $created = CarbonImmutable::instance($order['row']['created_at'])->utc()->toDateTimeString();
            $failed = $order['row']['status'] === Order::FAILED;
            $order['row'] = [
                'demo_key' => self::KEY_PREFIX."mario:{$date}:{$meal}",
                'transaction_id' => null,
                'fulfillment_status' => $failed ? null : ($order['row']['fulfillment_status'] === Order::CANCELLED ? Order::CANCELLED : Order::RECEIVED),
                'delivered_at' => null,
                'created_at' => $created,
                'updated_at' => $created,
            ] + $order['row'];
            $order['registered'] = false;
            $orders[] = $order;
        }

        return $orders;
    }

    // ---------------------------------------------------------------- moving forward to now

    /** status of a live order at $now: a pure function of the order, so every run agrees */
    private function status(array $row, int $prep, CarbonImmutable $now): array
    {
        if ($row['status'] !== Order::PAID || $row['fulfillment_status'] === Order::CANCELLED) {
            return $row;
        }
        $created = strtotime($row['created_at'].' UTC');
        $deliveredAt = $created + 60 * ($prep + (new Rng('eta:'.$row['demo_key']))->int(10, 30));
        $elapsed = $now->timestamp - $created;
        $row['fulfillment_status'] = match (true) {
            $now->timestamp >= $deliveredAt => Order::DELIVERED,
            $elapsed < $prep * 18 => Order::RECEIVED,
            $elapsed < $prep * 60 => Order::PREPARING,
            default => Order::OUT_FOR_DELIVERY,
        };
        $row['delivered_at'] = $row['fulfillment_status'] === Order::DELIVERED ? gmdate('Y-m-d H:i:s', $deliveredAt) : null;
        $row['updated_at'] = $row['delivered_at'] ?? $row['created_at'];

        return $row;
    }

    /** demo orders still on their way: live ones move with status(), the seeders' ones are closed */
    private function closeOrders(CarbonImmutable $now): void
    {
        $open = [Order::RECEIVED, Order::PREPARING, Order::OUT_FOR_DELIVERY];
        $prep = DB::table('restaurants')->pluck('prep_minutes', 'id');
        $live = DemoRows::query('orders', fn ($q) => $q->whereIn('fulfillment_status', $open)->where('demo_key', 'like', self::KEY_PREFIX.'%'))
            ->get(['id', 'restaurant_id', 'demo_key', 'status', 'fulfillment_status', 'created_at']);
        foreach ($live as $o) {
            $row = $this->status((array) $o, (int) ($prep[$o->restaurant_id] ?? 20) ?: 20, $now);
            if ($row['fulfillment_status'] !== $o->fulfillment_status) {
                DemoRows::update('orders', fn ($q) => $q->where('id', $o->id), array_intersect_key($row, array_flip(['fulfillment_status', 'delivered_at', 'updated_at'])));
                $this->counts['closed']++;
            }
        }

        $limit = $now->subMinutes(self::SEEDED_DELIVERY_MINUTES)->toDateTimeString();
        $seeded = DemoRows::query('orders', fn ($q) => $q->whereIn('fulfillment_status', $open)->where('demo_key', 'not like', self::KEY_PREFIX.'%')
            ->where('created_at', '<=', $limit))->get(['id', 'created_at']);
        foreach ($seeded as $o) {
            $delivered = gmdate('Y-m-d H:i:s', strtotime($o->created_at.' UTC') + self::SEEDED_DELIVERY_MINUTES * 60);
            DemoRows::update('orders', fn ($q) => $q->where('id', $o->id), ['fulfillment_status' => Order::DELIVERED, 'delivered_at' => $delivered, 'updated_at' => $delivered]);
            $this->counts['closed']++;
        }
    }

    /** reviews that are due: delivered live orders of customer accounts, written some hours after the delivery */
    private function reviews(CarbonImmutable $now, CarbonImmutable $since): void
    {
        $orders = DemoRows::query('orders', fn ($q) => $q->where('orders.demo_key', 'like', self::KEY_PREFIX.'%')
            ->where('orders.fulfillment_status', Order::DELIVERED)->whereNotNull('orders.user_id')
            ->where('orders.delivered_at', '>=', $since->toDateTimeString())
            ->whereNotExists(fn ($s) => $s->from('reviews')->whereColumn('reviews.order_id', 'orders.id')))
            ->join('users as u', 'u.id', '=', 'orders.user_id')->where('u.role', User::CUSTOMER)
            ->join('restaurants as r', 'r.id', '=', 'orders.restaurant_id')
            ->orderBy('orders.created_at')->orderBy('orders.demo_key')
            ->get(['orders.id', 'orders.demo_key', 'orders.user_id', 'orders.restaurant_id', 'orders.delivered_at', 'orders.created_at', 'u.name', 'r.name as restaurant', 'r.segment']);
        if ($orders->isEmpty()) {
            return;
        }
        $plates = DB::table('order_plate as op')->join('plates as p', 'p.id', '=', 'op.plate_id')
            ->whereIn('op.order_id', $orders->pluck('id'))
            ->where(fn ($q) => $q->whereNull('p.course')->orWhereNotIn('p.course', OrderHistorySeeder::DRINK_COURSES))
            ->orderBy('p.name')->get(['op.order_id', 'p.name'])->groupBy('order_id');
        $this->writer ??= ReviewWriter::fromFiles();

        $rows = [];
        foreach ($orders as $o) {
            $r = $this->restaurants[$o->restaurant_id] ?? ['romiti' => false, 'index' => null, 'name' => $o->restaurant, 'segment' => $o->segment ?: 'budget'];
            $rng = new Rng('review:'.$o->demo_key);
            if (! $rng->chance($r['romiti'] ? DemoOwnerHistorySeeder::REVIEW_CHANCE : ReviewsSeeder::REVIEW_CHANCE)) {
                continue;
            }
            $created = strtotime($o->delivered_at.' UTC') + $rng->int(40 * 60, 48 * 3600);
            if ($created > $now->timestamp) {
                continue;
            }
            $rating = $r['romiti']
                ? max(1, min(5, (int) round(DemoOwnerHistorySeeder::quality($r, DemoOwnerHistorySeeder::story($r['name']), $created) + $rng->between(-1.1, 0.9))))
                : ReviewsSeeder::rating((object) ['restaurant' => $o->restaurant, 'segment' => $o->segment], $rng);
            $band = ReviewWriter::band($rating);
            $comment = null;
            if ($rng->chance($r['romiti'] ? DemoOwnerHistorySeeder::COMMENT_CHANCE[$band] : ReviewsSeeder::COMMENT_CHANCE)) {
                $comment = $this->writer->comment($rng, $rating, $plates[$o->id]?->pluck('name')->unique()->values()->all() ?? []);
            }
            // a few inappropriate texts stay visible for the moderation demo (never answered)
            if ($comment !== null && $r['romiti'] && $r['index'] % 5 === 0 && $rng->chance(self::FLAG_CHANCE)) {
                $flagged = $this->writer->flaggedTexts();
                $category = ReviewWriter::FLAG_CATEGORIES[hexdec(substr(sha1($o->demo_key), 0, 4)) % count(ReviewWriter::FLAG_CATEGORIES)];
                $comment = $rng->pick(array_values($flagged[$category]));
            }
            $at = gmdate('Y-m-d H:i:s', $created);
            $key = DemoKeys::review($o->demo_key);
            $row = [
                'restaurant_id' => $o->restaurant_id, 'user_id' => $o->user_id, 'order_id' => $o->id, 'demo_key' => $key,
                'rating' => $rating, 'comment' => $comment, 'is_current' => true, 'reply' => null, 'replied_at' => null,
                'hidden_at' => null, 'created_at' => $at, 'updated_at' => $at,
            ];
            $reply = $this->plannedReply($key, $row, $r, $o->name);
            if ($reply && $reply['replied_at'] <= $now->toDateTimeString()) {
                $row = $reply + $row;
                $row['updated_at'] = $reply['replied_at'];
            }
            $rows[] = $row;
            $this->touched[$o->restaurant_id] = true;
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('reviews')->insert($chunk);
        }
        $this->counts['reviews'] += count($rows);
    }

    /** the owner's answer to a live review, null when there is none: a pure function of the review */
    private function plannedReply(string $reviewKey, array $review, array $r, string $customer): ?array
    {
        if ($review['comment'] === null || $review['rating'] === null) {
            return null;
        }
        $rng = new Rng('reply:'.$reviewKey);
        $band = ReviewWriter::band($review['rating']);
        $flagged = in_array($review['comment'], array_merge(...array_map('array_values', array_values($this->writer->flaggedTexts()))), true);
        if ($flagged || ! $rng->chance($r['romiti'] ? DemoOwnerHistorySeeder::REPLY_CHANCE[$band] : ReviewsSeeder::REPLY_CHANCE[$band])) {
            return null;
        }
        // the demo owner answers after one to three days; the others within two days
        $delay = $r['romiti'] ? $rng->int(86400, 3 * 86400) : $rng->int(90 * 60, 48 * 3600);

        return [
            'reply' => $this->writer->reply($rng, $review['rating'], $customer),
            'replied_at' => gmdate('Y-m-d H:i:s', strtotime($review['created_at'].' UTC') + $delay),
        ];
    }

    /** replies that became due since the review was written, only on reviews nobody touched */
    private function replies(CarbonImmutable $now, CarbonImmutable $since): void
    {
        $this->writer ??= ReviewWriter::fromFiles();
        $reviews = DemoRows::query('reviews', fn ($q) => $q->where('reviews.demo_key', 'like', 'rev:%')->whereNull('reviews.reply')
            ->whereNotNull('reviews.comment')->whereColumn('reviews.updated_at', 'reviews.created_at')
            ->where('reviews.created_at', '>=', $since->subDays(3)->toDateTimeString()))
            ->join('orders as o', 'o.id', '=', 'reviews.order_id')->where('o.demo_key', 'like', self::KEY_PREFIX.'%')
            ->join('users as u', 'u.id', '=', 'reviews.user_id')
            ->get(['reviews.id', 'reviews.demo_key', 'reviews.restaurant_id', 'reviews.rating', 'reviews.comment', 'reviews.created_at', 'u.name']);
        foreach ($reviews as $v) {
            $r = $this->restaurants[$v->restaurant_id] ?? ['romiti' => false];
            $reply = $this->plannedReply($v->demo_key, (array) $v, $r, $v->name);
            if ($reply && $reply['replied_at'] <= $now->toDateTimeString()) {
                DemoRows::update('reviews', fn ($q) => $q->where('id', $v->id)->whereNull('reply'), $reply + ['updated_at' => $reply['replied_at']]);
                $this->counts['replies']++;
            }
        }
    }
}
