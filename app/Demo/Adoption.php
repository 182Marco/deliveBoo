<?php

namespace App\Demo;

use Database\Seeders\DemoOwnerHistorySeeder;
use Database\Seeders\OrderHistorySeeder;
use Database\Seeders\PlatesTableSeeder;
use Database\Seeders\RestaurantsTableSeeder;
use Database\Seeders\Support\CatalogPlan;
use Database\Seeders\Support\MenuPlan;
use Database\Seeders\UsersTableSeeder;
use Illuminate\Support\Facades\DB;

// foodsy:demo:adopt (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §9.15): gives their demo_key to the rows of an
// existing database that the seeders wrote before demo_key existed. It only SETS demo_key where it is
// null on rows it recognises with certainty, never deletes nor changes anything else.
//   users        email of a seeded account (historic, demo, generated owners, synthetic customer pools)
//   restaurants  name of a historic or generated restaurant
//   plates       (restaurant, name) of a historic plate or of the generated menu
//   orders       created up to the end of the install day in a seeded restaurant: the 2021 ones (legacy),
//                then the generated ones (transaction demo_/hub- or none) of a seeded customer
//   reviews      written up to the end of the install day on an order recognised above
// The keys are the ones the seeders write (DemoKeys): an adopted database equals an installed one.
final class Adoption
{
    // the original orders of the 2021 project (OrdersTableSeeder)
    private const LEGACY_BEFORE = '2022-01-01 00:00:00';
    private const CHUNK = 500;

    private string $cutoff;

    public function __construct(private Timeline $timeline, private string $profile)
    {
        // the generators close the install day in UTC (DemoOwnerHistorySeeder): midnight UTC after it,
        // later than the end of the Zurich day, so nothing the seeders wrote that day is left out
        $this->cutoff = $timeline->asOf->addDay()->toDateString().' 00:00:00';
    }

    /** @return array<string, int> table => rows marked (or to mark, with $dryRun) */
    public function run(bool $dryRun = false): array
    {
        $previous = [config('seeding.profile'), config('seeding.as_of')];
        config(['seeding.profile' => $this->profile, 'seeding.as_of' => $this->timeline->asOf->toDateString()]);
        try {
            $plan = CatalogPlan::restaurants();
            $restaurants = $this->restaurantNames($plan);
            $counts = [];
            $write = function (string $table, array $keys) use ($dryRun, &$counts) {
                $counts[$table] = count($keys);
                if (! $dryRun) {
                    self::write($table, $keys);
                }
            };

            $write('users', $this->users());
            $write('restaurants', $this->restaurants($restaurants));
            $write('plates', $this->plates($plan));
            $orders = $this->orders($restaurants);
            $write('orders', $orders);
            $write('reviews', $this->reviews($orders));

            return $counts;
        } finally {
            config(['seeding.profile' => $previous[0], 'seeding.as_of' => $previous[1]]);
        }
    }

    // ---------------------------------------------------------------- recognition

    private function users(): array
    {
        $profile = CatalogPlan::profile();
        $emails = array_merge(
            array_column(UsersTableSeeder::data(), 'email'),
            array_column(array_values(config('demo.accounts', [])), 'email'),
            array_column(CatalogPlan::owners(), 'email'),
            array_column(OrderHistorySeeder::customers($profile['customers']), 'email'),
            DemoOwnerHistorySeeder::customerEmails(),
        );
        $known = array_flip(array_map('strtolower', $emails));

        $keys = [];
        DB::table('users')->whereNull('demo_key')->orderBy('id')->select(['id', 'email'])
            ->chunk(2000, function ($rows) use ($known, &$keys) {
                foreach ($rows as $row) {
                    if (isset($known[strtolower($row->email)])) {
                        $keys[$row->id] = DemoKeys::user($row->email);
                    }
                }
            });

        return $keys;
    }

    private function restaurantNames(array $plan): array
    {
        return array_flip(array_merge(array_column(RestaurantsTableSeeder::data(), 'name'), array_column($plan, 'name')));
    }

    private function restaurants(array $names): array
    {
        $keys = [];
        foreach (DB::table('restaurants')->whereNull('demo_key')->orderBy('id')->get(['id', 'name', 'slug']) as $row) {
            if (isset($names[$row->name])) {
                $keys[$row->id] = DemoKeys::restaurant($row->slug);
            }
        }

        return $keys;
    }

    private function plates(array $plan): array
    {
        $known = [];
        foreach (PlatesTableSeeder::data() as $plate) {
            $known[$plate['restaurant']][$plate['name']] = true;
        }
        foreach ($plan as $r) {
            foreach (MenuPlan::build($r) as $item) {
                $known[$r['name']][$item['name']] = true;
            }
        }

        $keys = [];
        DB::table('plates as p')->join('restaurants as r', 'r.id', '=', 'p.restaurant_id')
            ->whereNull('p.demo_key')->orderBy('p.id')->select(['p.id', 'p.name', 'p.slug', 'r.name as restaurant'])
            ->chunk(2000, function ($rows) use ($known, &$keys) {
                foreach ($rows as $row) {
                    if (isset($known[$row->restaurant][$row->name])) {
                        $keys[$row->id] = DemoKeys::plate($row->slug);
                    }
                }
            });

        return $keys;
    }

    private function orders(array $restaurants): array
    {
        $profile = CatalogPlan::profile();
        $customers = array_flip(array_map('strtolower', array_merge(
            array_column(OrderHistorySeeder::customers($profile['customers']), 'email'),
            DemoOwnerHistorySeeder::customerEmails(),
            [(string) config('demo.accounts.customer.email')],
        )));

        $keys = [];
        $seen = [];
        DB::table('orders as o')->join('restaurants as r', 'r.id', '=', 'o.restaurant_id')
            ->whereNull('o.demo_key')->where('o.created_at', '<', $this->cutoff)->orderBy('o.id')
            ->select(['o.id', 'o.customer_email', 'o.created_at', 'o.transaction_id', 'r.name as restaurant'])
            ->chunk(5000, function ($rows) use ($restaurants, $customers, &$keys, &$seen) {
                foreach ($rows as $o) {
                    if (! isset($restaurants[$o->restaurant])) {
                        continue;
                    }
                    $legacy = $o->created_at < self::LEGACY_BEFORE;
                    $generated = isset($customers[strtolower($o->customer_email)])
                        && ($o->transaction_id === null || str_starts_with($o->transaction_id, 'demo_')
                            || str_starts_with($o->transaction_id, DemoOwnerHistorySeeder::TX_PREFIX));
                    if (! $legacy && ! $generated) {
                        continue;
                    }
                    // the same natural key twice: "#2" in id order, like the seeders
                    $key = DemoKeys::order($o->restaurant, $o->customer_email, $o->created_at, $legacy);
                    $seen[$key] = ($seen[$key] ?? 0) + 1;
                    $keys[$o->id] = $seen[$key] === 1 ? $key : $key.'#'.$seen[$key];
                }
            });

        return $keys;
    }

    private function reviews(array $orderKeys): array
    {
        $keys = [];
        DB::table('reviews as v')->join('orders as o', 'o.id', '=', 'v.order_id')
            ->whereNull('v.demo_key')->where('v.created_at', '<', $this->cutoff)->orderBy('v.id')
            ->select(['v.id', 'v.order_id', 'o.demo_key'])
            ->chunk(5000, function ($rows) use ($orderKeys, &$keys) {
                foreach ($rows as $row) {
                    $orderKey = $orderKeys[$row->order_id] ?? $row->demo_key;
                    if ($orderKey !== null) {
                        $keys[$row->id] = DemoKeys::review($orderKey);
                    }
                }
            });

        return $keys;
    }

    // ---------------------------------------------------------------- writing

    /** one UPDATE … CASE per chunk, only on rows whose demo_key is still null */
    private static function write(string $table, array $keys): void
    {
        foreach (array_chunk($keys, self::CHUNK, true) as $chunk) {
            DB::transaction(function () use ($table, $chunk) {
                $bindings = [];
                foreach ($chunk as $id => $key) {
                    array_push($bindings, $id, $key);
                }
                $cases = implode(' ', array_fill(0, count($chunk), 'WHEN ? THEN ?'));
                $ids = implode(',', array_fill(0, count($chunk), '?'));
                DB::update(
                    "UPDATE {$table} SET demo_key = CASE id {$cases} END WHERE demo_key IS NULL AND id IN ({$ids})",
                    [...$bindings, ...array_keys($chunk)],
                );
            }, 1);
        }
    }
}
