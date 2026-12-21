<?php

namespace Database\Seeders;

use App\Demo\DemoKeys;
use App\Order;
use App\Plate;
use Database\Seeders\Support\Catalog;
use Database\Seeders\Support\CatalogPlan;
use Database\Seeders\Support\Rng;
use Database\Seeders\Support\SeedTime;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Order history of the generated restaurants, the 23 months before the install day: synthetic customers
// (some regulars, many occasional), lunch and dinner peaks, quantities and the unit price paid.
// The restaurants of the demo owner are left to DemoOwnerHistorySeeder.
// Idempotent: a restaurant that already has orders is skipped.
class OrderHistorySeeder extends Seeder
{
    // The orders of the other restaurants are few and recent: the last `others_window_days` days (config/seeding.php) up to TO_DAYS days before
    // the install day (installed on 2026-11-23 with 90 days: 2026-08-25 → 2026-11-21), SeedTime. foodsy:cron keeps the window sliding
    // (App\Demo\Pruning deletes what falls out of it).
    public const TO_DAYS = 2;

    public static function windowDays(): int
    {
        return (int) config('seeding.others_window_days', 90);
    }

    public static function from(): string
    {
        return SeedTime::daysBefore(self::TO_DAYS + self::windowDays());
    }

    public static function to(): string
    {
        return SeedTime::daysBefore(self::TO_DAYS);
    }

    // courses that are drinks: an order has dishes and, sometimes, a drink (also CustomerProfilesSeeder)
    public const DRINK_COURSES = Plate::DRINK_COURSES;

    // average orders per restaurant by segment (full profile)
    public const VOLUME = [
        'fast_food' => 70, 'budget' => 55, 'street_food' => 45, 'ethnic' => 40, 'trattoria' => 35,
        'traditional' => 30, 'premium' => 18, 'fine_dining' => 10, 'starred' => 8,
    ];

    public function run(): void
    {
        $profile = CatalogPlan::profile();
        // the demo owner's group has its own, much longer history (DemoOwnerHistorySeeder)
        $plan = array_values(array_filter(CatalogPlan::restaurants(), fn ($r) => $r['owner'] !== CatalogPlan::ROMITI));
        $ids = DB::table('restaurants')->whereIn('name', array_column($plan, 'name'))->pluck('id', 'name');
        $withOrders = DB::table('orders')->whereIn('restaurant_id', $ids)->distinct()->pluck('restaurant_id')->flip();
        $customers = self::customers($profile['customers']);
        $customerWeights = array_map(fn ($i) => 1 / (1 + $i / 8), array_keys($customers));
        $from = Carbon::parse(self::from());
        $days = (int) $from->diffInDays(Carbon::parse(self::to()));

        foreach (array_chunk($plan, 25) as $batch) {
            DB::transaction(function () use ($batch, $ids, $withOrders, $customers, $customerWeights, $profile, $from, $days) {
                $orders = [];
                foreach ($batch as $r) {
                    $restaurantId = $ids[$r['name']] ?? throw new \RuntimeException('OrderHistorySeeder: run CatalogRestaurantsSeeder first.');
                    if (isset($withOrders[$restaurantId])) {
                        continue;
                    }
                    $menu = DB::table('plates')->where('restaurant_id', $restaurantId)->whereNull('deleted_at')
                        // the RNG picks dishes by position: an explicit order (the one MySQL and SQLite already returned through the
                        // index on restaurant_id + availability, then id), because PostgreSQL returns heap order, which changes
                        // after any update or vacuum and made the same seed generate different orders (DemoInstallTest)
                        ->orderBy('availability')->orderBy('id')
                        ->get(['id', 'price', 'course'])->all();
                    if (! $menu) {
                        throw new \RuntimeException("OrderHistorySeeder: {$r['name']} has no plates, run MenusSeeder first.");
                    }
                    $food = array_values(array_filter($menu, fn ($p) => ! in_array($p->course, self::DRINK_COURSES, true))) ?: $menu;
                    $drinks = array_values(array_diff_key($menu, $food)) ?: $menu;
                    $rng = new Rng("orders:{$r['name']}");
                    // popularity: some places sell three times more than others
                    $count = (int) round(self::VOLUME[$r['segment']] * $rng->between(0.3, 1.8) * $profile['orders_scale']);
                    // a regular customer of this place orders here again and again
                    $regulars = array_map(fn () => $rng->weighted($customerWeights), range(1, 3));
                    for ($n = 0; $n < $count; $n++) {
                        $customer = $customers[$rng->chance(0.35) ? $rng->pick($regulars) : $rng->weighted($customerWeights)];
                        $orders[] = self::order($restaurantId, $r, $customer, $food, $drinks, $rng, $from, $days);
                    }
                }
                self::insert($orders);
            });
        }
    }

    private static function order(int $restaurantId, array $r, array $customer, array $food, array $drinks, Rng $rng, Carbon $from, int $days): array
    {
        // lunch or dinner peaks; bakeries and cafés in the morning
        $hour = in_array($r['cuisine'], ['bakery', 'pastry', 'brunch'], true)
            ? $rng->int(7, 16)
            : ($rng->chance(0.35) ? $rng->int(12, 14) : $rng->int(19, 22));
        $created = $from->copy()->addDays($rng->int(0, $days))->setTime($hour, $rng->int(0, 59), $rng->int(0, 59));

        $lines = [];
        $dishes = $rng->int(1, min(4, count($food)));
        foreach (array_slice($rng->shuffle($food), 0, $dishes) as $plate) {
            $lines[$plate->id] = [$rng->chance(0.75) ? 1 : $rng->int(2, 3), (float) $plate->price];
        }
        if ($rng->chance(0.5)) {
            $drink = $rng->pick($drinks);
            $lines[$drink->id] ??= [$rng->int(1, 2), (float) $drink->price];
        }
        $total = round(array_sum(array_map(fn ($l) => $l[0] * $l[1], $lines)), 2);

        // the last day: orders still on the way; a few historic orders failed or were cancelled
        $recent = $created->greaterThan(Carbon::parse(self::to())->subDay());
        $x = $rng->float();
        [$status, $fulfillment] = match (true) {
            $x < 0.03 => [Order::FAILED, null],
            $x < 0.05 => [Order::PAID, Order::CANCELLED],
            $recent => [Order::PAID, $rng->pick([Order::RECEIVED, Order::PREPARING, Order::OUT_FOR_DELIVERY])],
            default => [Order::PAID, Order::DELIVERED],
        };

        return [
            'row' => [
                'restaurant_id' => $restaurantId,
                'price' => $total,
                'status' => $status,
                'payment_driver' => 'fake',
                'transaction_id' => $status === Order::PAID ? 'demo_' . substr(hash('sha1', "{$r['name']}|{$created}|{$customer['email']}"), 0, 12) : null,
                'payment_error' => $status === Order::FAILED ? 'Do Not Honor' : null,
                'fulfillment_status' => $fulfillment,
                'delivered_at' => $fulfillment === Order::DELIVERED ? $created->copy()->addMinutes($r['prep_minutes'] + $rng->int(10, 30)) : null,
                'customer_name' => $customer['name'],
                'customer_lastName' => $customer['last_name'],
                'customer_email' => $customer['email'],
                'customer_phone' => $customer['phone'],
                'customer_address' => $customer['address'],
                'created_at' => $created,
                'updated_at' => $created,
            ],
            'lines' => $lines,
        ];
    }

    // share of the order lines of a customisable dish that were customised (.claude/plans/PIANO_PERSONALIZZAZIONE.md)
    public const CUSTOMISED_SHARE = 0.15;

    /**
     * Writes generated orders with their lines and their demo_key (App\Demo\DemoKeys::order).
     *
     * @return int[] the ids of the inserted orders, in the same order as $orders
     */
    public static function insert(array $orders): array
    {
        $orders = self::customise($orders);
        $names = DB::table('restaurants')->whereIn('id', array_unique(array_map(fn ($o) => $o['row']['restaurant_id'], $orders)))->pluck('name', 'id');
        $keys = DemoKeys::orders(array_map(fn ($o) => [$names[$o['row']['restaurant_id']], $o['row']['customer_email'], $o['row']['created_at']], $orders));
        foreach ($orders as $i => &$o) {
            // the generator of the live days (App\Demo\Continuation) brings its own keys
            $o['row']['demo_key'] ??= $keys[$i];
        }
        unset($o);
        $all = [];
        foreach (array_chunk($orders, 500) as $chunk) {
            // seeding runs alone: the rows of one insert get consecutive ids, in order
            $before = (int) DB::table('orders')->max('id');
            DB::table('orders')->insert(array_column($chunk, 'row'));
            $ids = DB::table('orders')->where('id', '>', $before)->orderBy('id')->pluck('id')->all();
            if (count($ids) !== count($chunk)) {
                throw new \RuntimeException('OrderHistorySeeder: unexpected order ids, run it without concurrent writes.');
            }
            $pivot = [];
            foreach ($chunk as $k => $o) {
                foreach ($o['lines'] as $plateId => $line) {
                    [$qty, $price] = $line;
                    $pivot[] = [
                        'order_id' => $ids[$k], 'plate_id' => $plateId, 'quantity' => $qty, 'unit_price' => $price,
                        'options' => $line[2] ?? null, 'options_key' => $line[3] ?? '',
                    ];
                }
            }
            foreach (array_chunk($pivot, 1000) as $p) {
                DB::table('order_plate')->insert($p);
            }
            array_push($all, ...$ids);
        }

        return $all;
    }

    /**
     * Some lines of the dishes with extras were customised: an ingredient left out (free) and/or one or two
     * extras, paid at their price. The unit price and the total of the order grow with the surcharge, and
     * the line keeps the snapshot of the options like App\Plates\PlateOptions::describe(). Deterministic:
     * the generator is keyed by the customer, the time and the dish.
     */
    private static function customise(array $orders): array
    {
        $plateIds = collect($orders)->flatMap(fn ($o) => array_keys($o['lines']))->unique()->values();
        $extras = DB::table('plate_extras as e')->join('ingredients as i', 'i.id', '=', 'e.ingredient_id')
            ->whereIn('e.plate_id', $plateIds)->orderBy('e.position')->orderBy('e.id')
            ->get(['e.id', 'e.plate_id', 'e.price', 'e.max_quantity', 'i.name'])->groupBy('plate_id');
        if ($extras->isEmpty()) {
            return $orders;
        }
        $removable = DB::table('plate_ingredient as pi')->join('ingredients as i', 'i.id', '=', 'pi.ingredient_id')
            ->whereIn('pi.plate_id', $extras->keys())->where('pi.removable', true)
            ->get(['pi.plate_id', 'i.id', 'i.name'])->groupBy('plate_id');
        $slugs = DB::table('plates')->whereIn('id', $extras->keys())->pluck('slug', 'id');

        foreach ($orders as &$o) {
            foreach ($o['lines'] as $plateId => &$line) {
                if (! $extras->has($plateId)) {
                    continue;
                }
                $rng = new Rng("options:{$o['row']['customer_email']}|{$o['row']['created_at']}|{$slugs[$plateId]}");
                if (! $rng->chance(self::CUSTOMISED_SHARE)) {
                    continue;
                }
                $removed = [];
                $candidates = $removable->get($plateId, collect())->all();
                if ($candidates && $rng->chance(0.5)) {
                    $pick = $rng->pick($candidates);
                    $removed[] = ['id' => (int) $pick->id, 'name' => Str::ucfirst($pick->name)];
                }
                $added = [];
                if (! $removed || $rng->chance(0.5)) {
                    $picked = array_slice($rng->shuffle($extras[$plateId]->all()), 0, $rng->int(1, 2));
                    usort($picked, fn ($a, $b) => $a->id <=> $b->id);
                    foreach ($picked as $extra) {
                        $added[] = [
                            'id' => (int) $extra->id, 'name' => Str::ucfirst($extra->name),
                            'quantity' => min($extra->max_quantity, $rng->chance(0.2) ? 2 : 1), 'unit_price' => (float) $extra->price,
                        ];
                    }
                }
                $surcharge = round(array_sum(array_map(fn ($e) => $e['quantity'] * $e['unit_price'], $added)), 2);
                $key = implode('|', array_filter([
                    $removed ? 'r' . $removed[0]['id'] : '',
                    $added ? 'a' . implode('.', array_map(fn ($e) => "{$e['id']}x{$e['quantity']}", $added)) : '',
                ]));
                [$qty, $price] = $line;
                $line = [$qty, round($price + $surcharge, 2), json_encode(['removed' => $removed, 'added' => $added]), $key];
                $o['row']['price'] = round($o['row']['price'] + $qty * $surcharge, 2);
            }
            unset($line);
        }
        unset($o);

        return $orders;
    }

    // synthetic customers: the first ones are the most frequent
    public static function customers(int $n): array
    {
        $people = Catalog::data('people');
        $cities = Catalog::data('cities');
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $rng = new Rng("customer:{$i}");
            $first = $people['first'][($i * 11 + 1) % count($people['first'])];
            $last = $people['last'][($i * 17 + 9) % count($people['last'])];
            $out[] = [
                'name' => $first,
                'last_name' => $last,
                'email' => Catalog::slug($first) . '.' . str_replace('-', '', Catalog::slug($last)) . ($i >= 60 ? $i : '') . '@' . $people['domains'][($i + 1) % 3],
                'phone' => '07' . $rng->pick([6, 7, 8, 9]) . ' ' . $rng->int(100, 999) . ' ' . $rng->int(10, 99) . ' ' . $rng->int(10, 99),
                'address' => $rng->pick($cities['streets']) . ' ' . $rng->int(1, 200),
            ];
        }

        return $out;
    }
}
