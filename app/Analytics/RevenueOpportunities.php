<?php

namespace App\Analytics;

use App\Order;
use App\Promotion;
use App\Restaurant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Where a restaurateur's revenue comes from and which offer is worth trying (.claude/plans/restaurateur-revenue-agent-fix.md):
 * the figures behind the assistant's tool revenue_opportunities. Everything is computed here, so the model never writes the
 * joins that timed out or were cut.
 *
 * The scope is the list of restaurant ids given by the caller AFTER the ownership check: every query filters by it. Customer
 * emails are used only to count new and returning customers and never leave this class.
 *
 * Money, one definition for every figure:
 *  - price     = what the customer paid for the dishes, discounts already taken off (delivery is never charged);
 *  - subtotal  = dishes before discounts; NULL when no promotion was recorded on the order, then price + discount;
 *  - line value = quantity * unit_price - line discount: discounts on the whole order are NOT split over the lines.
 */
final class RevenueOpportunities
{
    public const DEFAULT_DAYS = 90;

    public const MAX_DAYS = 365;

    /** below this many completed orders nothing is recommended */
    public const MIN_ORDERS = 30;

    /** restaurants that get dishes, pairs and promotions; the others get one summary line each (declared in `omitted`) */
    public const DETAILED = 6;

    private const PROMOTIONS_PER_RESTAURANT = 4;

    private const BANDS = ['breakfast' => [6, 11], 'lunch' => [11, 15], 'afternoon' => [15, 18], 'dinner' => [18, 23], 'night' => [23, 6]];

    // the services an offer can be aimed at
    private const TARGET_BANDS = ['lunch', 'dinner'];

    private const MIN_SLOT_ORDERS = 5;

    private const WEEKDAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    private const TICKETS = ['under 10' => 10, '10-19.99' => 20, '20-29.99' => 30, '30 and over' => PHP_INT_MAX];

    private const PERCENT = 10;

    private const AMOUNT = 3;

    private const UPLIFTS = [10, 20];

    /**
     * @param  list<int>  $ids  restaurants of the owner
     * @param  int|null  $days  null = 90 days, widened to 365 when there are too few orders
     * @return array<string, mixed>
     */
    public static function analyse(array $ids, ?int $days = null, ?CarbonImmutable $now = null): array
    {
        $now = ($now ?? CarbonImmutable::now())->setTimezone(Restaurant::TIMEZONE);
        $widened = false;
        $window = $days ?? self::DEFAULT_DAYS;
        if ($days === null && self::completed($ids, $now, $window)->count() < self::MIN_ORDERS) {
            $window = self::MAX_DAYS;
            $widened = true;
        }

        $names = Restaurant::whereIn('id', $ids)->orderBy('id')->pluck('name', 'id')->all();
        $read = self::readOrders($ids, $now, $window);
        $lines = self::readLines($ids, $now, $window);
        $from = $now->subDays($window - 1)->startOfDay();
        $count = $read['total']['orders'];

        $restaurants = [];
        foreach ($names as $id => $name) {
            $r = $read['restaurants'][$id] ?? ['orders' => 0, 'cents' => 0, 'slots' => []];
            $restaurants[$id] = [
                'restaurant' => $name,
                'orders' => $r['orders'],
                'paid_eur' => self::eur($r['cents']),
                'avg_ticket_eur' => self::avg($r['cents'], $r['orders']),
                'weakest_slot' => self::slotRows($r['slots'], $from, $now, self::MIN_SLOT_ORDERS)[0] ?? null,
            ];
        }
        uasort($restaurants, fn ($a, $b) => [$b['paid_eur'], $a['restaurant']] <=> [$a['paid_eur'], $b['restaurant']]);
        $detailed = array_slice(array_keys($restaurants), 0, self::DETAILED);
        $promotions = self::promotions($ids, $now, $window);
        $sold = self::neverSold($detailed, $lines['sold']);
        foreach ($restaurants as $id => &$row) {
            $row['promotions_defined'] = count($promotions[$id] ?? []);
            if (in_array($id, $detailed, true)) {
                $row += self::dishes($lines['dishes'][$id] ?? [], $lines['pairs'][$id] ?? [], $row['orders']);
                $row['available_dishes_with_no_sale'] = $sold[$id] ?? 0;
                $row['promotions'] = array_slice($promotions[$id] ?? [], 0, self::PROMOTIONS_PER_RESTAURANT);
            }
        }
        unset($row);

        $slots = self::slotRows($read['slots'], $from, $now, self::MIN_SLOT_ORDERS);
        $byValue = $slots;
        usort($byValue, fn ($a, $b) => $b['paid_eur_per_day'] <=> $a['paid_eur_per_day']);
        $sufficient = $count >= self::MIN_ORDERS;

        return [
            'data_sufficient' => $sufficient,
            'period' => [
                'from' => $from->toDateString(), 'to' => $now->toDateString(), 'days' => $window,
                'note' => $widened ? 'Widened from '.self::DEFAULT_DAYS.' to '.self::MAX_DAYS.' days because of too few orders.' : 'Zurich calendar days; today is not finished.',
            ],
            'definitions' => [
                'paid_eur' => 'What customers paid for completed orders, discounts already deducted, no delivery fee. It is revenue from orders, NOT profit or margin: no cost or fee data.',
                'gross_eur' => 'Dishes before discounts (price + discount where no subtotal was recorded).',
                'line_value_eur' => 'Quantity x unit price minus line discounts; discounts on the whole order are not split over dishes.',
                'bands' => 'Local hours: lunch 11-15, afternoon 15-18, dinner 18-23, night 23-06, breakfast 06-11.',
            ],
            'totals' => [
                'restaurants' => count($names),
                'completed_orders' => $count,
                'paid_eur' => self::eur($read['total']['cents']),
                'avg_ticket_eur' => self::avg($read['total']['cents'], $count),
                'gross_eur' => self::eur($read['total']['gross']),
                'discounts_eur' => self::eur($read['total']['discount']),
                'orders_with_a_discount' => $read['total']['discounted'],
            ],
            'slots' => [
                'strongest' => array_slice($byValue, 0, 3),
                'weakest_lunch_or_dinner' => array_slice($slots, 0, 3),
                'by_band' => $read['bands'],
            ],
            'ticket_buckets' => array_values(array_map(fn ($label) => [
                'ticket_eur' => $label, 'orders' => $read['tickets'][$label]['orders'], 'paid_eur' => self::eur($read['tickets'][$label]['cents']),
            ], array_keys(self::TICKETS))),
            'customers' => $read['customers'],
            'restaurants' => array_values($restaurants),
            'offer_simulation' => $sufficient ? self::simulate($read['targets'], $from, $now, $window) : null,
            'audit' => [
                'completed_orders_excluded_price_missing_or_not_positive' => $read['audit']['excluded'],
                'orders_where_subtotal_minus_discount_differs_from_price' => $read['audit']['mismatch'],
                'orders_where_lines_do_not_add_up_to_gross' => $lines['mismatch'],
                'orders_without_lines' => max(0, $count - $lines['orders']),
            ],
            'omitted' => count($restaurants) > self::DETAILED
                ? 'Dishes, pairs and promotion details are given for the '.self::DETAILED.' restaurants with most paid value; the other '.(count($restaurants) - self::DETAILED).' have a summary line. Ask for one restaurant to see its details.'
                : 'Nothing: every restaurant is detailed.',
        ];
    }

    /** completed orders of the window, with a usable price or not */
    private static function completed(array $ids, CarbonImmutable $now, int $days): Builder
    {
        return DB::table('orders as o')->whereIn('o.restaurant_id', $ids)->whereRaw(OrderMetrics::COMPLETED)
            ->where('o.created_at', '>=', $now->subDays($days - 1)->startOfDay()->utc()->toDateTimeString())
            ->where('o.created_at', '<=', $now->utc()->toDateTimeString());
    }

    /** one streamed pass over the orders of the window */
    private static function readOrders(array $ids, CarbonImmutable $now, int $days): array
    {
        $first = self::firstOrders($ids, $now, $days);
        $out = [
            'total' => ['orders' => 0, 'cents' => 0, 'gross' => 0, 'discount' => 0, 'discounted' => 0],
            'restaurants' => [], 'slots' => [], 'bands' => [], 'targets' => [],
            'tickets' => array_fill_keys(array_keys(self::TICKETS), ['orders' => 0, 'cents' => 0]),
            'audit' => ['excluded' => 0, 'mismatch' => 0],
        ];
        $new = $returning = [];
        $newOrders = $oldOrders = $unknown = 0;

        foreach (self::completed($ids, $now, $days)->select('o.id', 'o.restaurant_id', 'o.price', 'o.subtotal', 'o.discount', 'o.created_at', 'o.customer_email')->cursor() as $o) {
            $cents = $o->price === null ? 0 : self::cents($o->price);
            if ($cents <= 0) {
                $out['audit']['excluded']++;

                continue;
            }
            $discount = self::cents($o->discount ?? 0);
            $gross = $o->subtotal === null ? $cents + $discount : self::cents($o->subtotal);
            $out['audit']['mismatch'] += $discount < 0 || abs($gross - $discount - $cents) > 1 ? 1 : 0;

            $at = CarbonImmutable::parse($o->created_at, 'UTC')->setTimezone(Restaurant::TIMEZONE);
            $band = self::band((int) $at->format('G'));
            $slot = ($at->dayOfWeekIso - 1).'|'.$band;
            $rid = (int) $o->restaurant_id;

            $out['total']['orders']++;
            $out['total']['cents'] += $cents;
            $out['total']['gross'] += $gross;
            $out['total']['discount'] += $discount;
            $out['total']['discounted'] += $discount > 0 ? 1 : 0;
            $out['restaurants'][$rid] ??= ['orders' => 0, 'cents' => 0, 'slots' => []];
            $out['restaurants'][$rid]['orders']++;
            $out['restaurants'][$rid]['cents'] += $cents;
            foreach ([&$out['slots'][$slot], &$out['restaurants'][$rid]['slots'][$slot]] as &$cell) {
                $cell ??= [0, 0];
                $cell[0]++;
                $cell[1] += $cents;
            }
            unset($cell);
            $out['bands'][$band] ??= ['orders' => 0, 'cents' => 0];
            $out['bands'][$band]['orders']++;
            $out['bands'][$band]['cents'] += $cents;
            if (in_array($band, self::TARGET_BANDS, true)) {
                $out['targets'][$slot][] = $cents;
            }
            foreach (self::TICKETS as $label => $below) {
                if ($below === PHP_INT_MAX || $cents < $below * 100) {
                    $out['tickets'][$label]['orders']++;
                    $out['tickets'][$label]['cents'] += $cents;
                    break;
                }
            }

            $key = $o->customer_email === null ? null : $rid.'|'.mb_strtolower($o->customer_email);
            if ($key === null || ! isset($first[$key])) {
                $unknown++;
            } elseif ($first[$key] === (string) $o->created_at) {
                $newOrders++;
                $new[$key] = true;
            } else {
                $oldOrders++;
                $returning[$key] = true;
            }
        }

        ksort($out['bands']);
        $out['bands'] = array_map(fn ($band, $v) => ['band' => $band, 'orders' => $v['orders'], 'paid_eur' => self::eur($v['cents']), 'avg_ticket_eur' => self::avg($v['cents'], $v['orders'])],
            array_keys($out['bands']), $out['bands']);
        $out['customers'] = [
            'new_customers' => count($new), 'returning_customers' => count($returning + $new) - count($new),
            'first_orders' => $newOrders, 'repeat_orders' => $oldOrders, 'orders_without_customer' => $unknown,
            'note' => 'Per restaurant. "New" = first completed order in the recorded history still held (detail older than 36 months is removed).',
        ];

        return $out;
    }

    /** restaurant|email => first completed order ever, only for the customers of the window: one grouped query, no correlated subquery */
    private static function firstOrders(array $ids, CarbonImmutable $now, int $days): array
    {
        $inWindow = self::completed($ids, $now, $days)->select('o.restaurant_id', 'o.customer_email')->distinct();
        $first = [];
        $rows = DB::table('orders as o')
            ->joinSub($inWindow, 'w', fn ($j) => $j->on('w.restaurant_id', '=', 'o.restaurant_id')->on('w.customer_email', '=', 'o.customer_email'))
            ->whereRaw(OrderMetrics::COMPLETED)
            ->groupBy('o.restaurant_id', 'o.customer_email')
            ->selectRaw('o.restaurant_id as restaurant_id, o.customer_email as email, MIN(o.created_at) as first_at')
            ->cursor();
        foreach ($rows as $row) {
            $first[$row->restaurant_id.'|'.mb_strtolower((string) $row->email)] = (string) $row->first_at;
        }

        return $first;
    }

    /** one streamed pass over the lines, order after order: dishes, pairs of dishes and the check of the line totals */
    private static function readLines(array $ids, CarbonImmutable $now, int $days): array
    {
        $out = ['dishes' => [], 'pairs' => [], 'sold' => [], 'mismatch' => 0, 'orders' => 0];
        $current = null;
        $plates = [];
        $sum = 0;
        $gross = 0;
        $rid = 0;
        $close = function () use (&$out, &$current, &$plates, &$sum, &$gross, &$rid) {
            if ($current === null) {
                return;
            }
            $out['orders']++;
            $out['mismatch'] += abs($sum - $gross) > 1 ? 1 : 0;
            ksort($plates);
            $list = array_keys($plates);
            foreach ($list as $i => $a) {
                $out['dishes'][$rid][$a]['orders'] = ($out['dishes'][$rid][$a]['orders'] ?? 0) + 1;
                foreach (array_slice($list, $i + 1) as $b) {
                    $out['pairs'][$rid]["{$a}|{$b}"] = ($out['pairs'][$rid]["{$a}|{$b}"] ?? 0) + 1;
                }
            }
        };

        $rows = self::completed($ids, $now, $days)->where('o.price', '>', 0)
            ->join('order_plate as l', 'l.order_id', '=', 'o.id')->leftJoin('plates as p', 'p.id', '=', 'l.plate_id')
            ->orderBy('o.id')
            ->select('o.id as order_id', 'o.restaurant_id', 'o.price', 'o.subtotal', 'o.discount', 'l.plate_id', 'l.quantity', 'l.unit_price', 'l.discount as line_discount', 'p.name')
            ->cursor();
        foreach ($rows as $l) {
            if ($current !== $l->order_id) {
                $close();
                $current = $l->order_id;
                $plates = [];
                $sum = 0;
                $rid = (int) $l->restaurant_id;
                $gross = $l->subtotal === null ? self::cents($l->price) + self::cents($l->discount ?? 0) : self::cents($l->subtotal);
            }
            $plate = (int) $l->plate_id;
            $list = self::cents($l->unit_price) * (int) $l->quantity;
            $sum += $list;
            $plates[$plate] = true;
            $out['sold'][$plate] = true;
            $out['dishes'][$rid][$plate] ??= ['name' => (string) $l->name, 'units' => 0, 'cents' => 0, 'orders' => 0];
            $out['dishes'][$rid][$plate]['name'] = (string) $l->name;
            $out['dishes'][$rid][$plate]['units'] = ($out['dishes'][$rid][$plate]['units'] ?? 0) + (int) $l->quantity;
            $out['dishes'][$rid][$plate]['cents'] = ($out['dishes'][$rid][$plate]['cents'] ?? 0) + $list - self::cents($l->line_discount ?? 0);
        }
        $close();

        return $out;
    }

    private static function dishes(array $dishes, array $pairs, int $orders): array
    {
        $rows = [];
        foreach ($dishes as $d) {
            $rows[] = ['dish' => $d['name'], 'units' => $d['units'], 'line_value_eur' => self::eur($d['cents']), 'in_orders_pct' => $orders ? round(100 * $d['orders'] / $orders, 1) : 0.0];
        }
        usort($rows, fn ($a, $b) => [$b['line_value_eur'], $a['dish']] <=> [$a['line_value_eur'], $b['dish']]);
        arsort($pairs);
        $top = [];
        foreach (array_slice($pairs, 0, 3, true) as $key => $n) {
            [$a, $b] = explode('|', $key);
            $top[] = ['dishes' => $dishes[(int) $a]['name'].' + '.$dishes[(int) $b]['name'], 'orders' => $n, 'of_orders_pct' => $orders ? round(100 * $n / $orders, 1) : 0.0];
        }

        return [
            'top_dishes' => array_slice($rows, 0, 3),
            'bottom_dishes' => array_reverse(array_slice($rows, max(3, count($rows) - 3))),
            'top_pairs' => $top,
        ];
    }

    /** @return array<int, int> restaurant => available dishes of the menu without a sale in the window */
    private static function neverSold(array $ids, array $sold): array
    {
        $count = [];
        foreach (DB::table('plates')->whereIn('restaurant_id', $ids)->whereNull('deleted_at')->where('availability', 'available')->get(['id', 'restaurant_id']) as $p) {
            if (! isset($sold[(int) $p->id])) {
                $count[(int) $p->restaurant_id] = ($count[(int) $p->restaurant_id] ?? 0) + 1;
            }
        }

        return $count;
    }

    /** @return array<int, list<array<string, mixed>>> every promotion of each restaurant with its uses in the window, most used first */
    private static function promotions(array $ids, CarbonImmutable $now, int $days): array
    {
        $uses = [];
        $rows = self::completed($ids, $now, $days)->join('promotion_redemptions as x', 'x.order_id', '=', 'o.id')->where('x.status', 'paid')
            ->groupBy('x.promotion_id')
            ->selectRaw('x.promotion_id as promotion_id, COUNT(*) as uses, SUM(x.discount) as discount, SUM(o.price) as paid')->get();
        foreach ($rows as $row) {
            $uses[(int) $row->promotion_id] = $row;
        }
        $out = [];
        foreach (Promotion::whereIn('restaurant_id', $ids)->orderByDesc('id')->get() as $p) {
            $u = $uses[$p->id] ?? null;
            $out[$p->restaurant_id][] = [
                'name' => $p->name, 'kind' => $p->kind, 'scope' => $p->scope, 'value' => $p->value, 'audience' => $p->audience,
                'state' => $p->state($now->utc()),
                'orders_using_it' => (int) ($u->uses ?? 0),
                'discount_given_eur' => round((float) ($u->discount ?? 0), 2),
                'paid_by_those_orders_eur' => round((float) ($u->paid ?? 0), 2),
            ];
        }
        foreach ($out as &$list) {
            usort($list, fn ($a, $b) => [$b['state'] === 'live', $b['orders_using_it']] <=> [$a['state'] === 'live', $a['orders_using_it']]);
        }

        return $out;
    }

    /** slots with enough orders, the weakest lunch/dinner one first (value per calendar day of that weekday) */
    private static function slotRows(array $slots, CarbonImmutable $from, CarbonImmutable $to, int $min): array
    {
        $days = self::weekdayCounts($from, $to);
        $rows = [];
        foreach ($slots as $key => [$orders, $cents]) {
            [$weekday, $band] = explode('|', $key);
            if ($orders < $min || ! in_array($band, self::TARGET_BANDS, true)) {
                continue;
            }
            $rows[] = [
                'weekday' => self::WEEKDAYS[(int) $weekday], 'band' => $band, 'orders' => $orders, 'paid_eur' => self::eur($cents),
                'avg_ticket_eur' => self::avg($cents, $orders), 'paid_eur_per_day' => round($cents / 100 / max(1, $days[(int) $weekday]), 2),
            ];
        }
        usort($rows, fn ($a, $b) => [$a['paid_eur_per_day'], $a['weekday'], $a['band']] <=> [$b['paid_eur_per_day'], $b['weekday'], $b['band']]);

        return $rows;
    }

    /**
     * The window worth waking up: the service (lunch or dinner) with the lower paid value per day, on the weekdays below
     * its own average. One offer can express it (weekdays + hours), and it holds enough orders to matter.
     *
     * @param  array<string, list<int>>  $targets  "weekday|band" => paid cents of each order
     * @return array{band: string, weekdays: list<int>, orders: list<int>}|null
     */
    private static function target(array $targets, CarbonImmutable $from, CarbonImmutable $to): ?array
    {
        $days = self::weekdayCounts($from, $to);
        $bands = [];
        foreach (self::TARGET_BANDS as $band) {
            $perDay = [];
            foreach (range(0, 6) as $weekday) {
                if (! empty($targets["{$weekday}|{$band}"]) && $days[$weekday] > 0) {
                    $perDay[$weekday] = array_sum($targets["{$weekday}|{$band}"]) / $days[$weekday];
                }
            }
            if ($perDay) {
                $bands[$band] = $perDay;
            }
        }
        if (! $bands) {
            return null;
        }
        uasort($bands, fn ($a, $b) => array_sum($a) / count($a) <=> array_sum($b) / count($b));
        $band = array_key_first($bands);
        $mean = array_sum($bands[$band]) / count($bands[$band]);
        $weekdays = array_keys(array_filter($bands[$band], fn ($v) => $v <= $mean));
        sort($weekdays);
        $orders = array_merge(...array_map(fn ($d) => $targets["{$d}|{$band}"], $weekdays));

        return count($orders) >= self::MIN_SLOT_ORDERS ? ['band' => $band, 'weekdays' => $weekdays, 'orders' => $orders] : null;
    }

    /** @return list<int> how many Mondays ... Sundays the window holds */
    private static function weekdayCounts(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $days = array_fill(0, 7, 0);
        for ($d = $from->startOfDay(); $d <= $to; $d = $d->addDay()) {
            $days[$d->dayOfWeekIso - 1]++;
        }

        return $days;
    }

    /**
     * Two offers the platform supports, applied to the recorded orders of the target window. The discount cost and the
     * break-even are arithmetic on those orders; the extra orders are an assumption, never a forecast.
     */
    private static function simulate(array $targets, CarbonImmutable $from, CarbonImmutable $to, int $days): ?array
    {
        $target = self::target($targets, $from, $to);
        if ($target === null) {
            return null;
        }
        $orders = $target['orders'];
        $weeks = $days / 7;
        $n = count($orders);
        $paid = array_sum($orders);
        $threshold = 5 * (int) floor($paid / $n / 500) + 5;

        $qualifying = count(array_filter($orders, fn ($c) => $c >= $threshold * 100));
        $candidates = [
            self::PERCENT.'% off the whole order' => [
                'setup' => ['kind' => 'percent', 'scope' => 'order', 'value' => self::PERCENT],
                'cost' => (int) round($paid * self::PERCENT / 100), 'qualifying' => $n,
            ],
            'EUR '.self::AMOUNT." off orders of at least EUR {$threshold}" => [
                'setup' => ['kind' => 'amount_off', 'scope' => 'order', 'value' => self::AMOUNT, 'min_subtotal' => $threshold],
                'cost' => $qualifying * self::AMOUNT * 100, 'qualifying' => $qualifying,
            ],
        ];
        // the threshold offer is preferred only when it is reachable (some orders already qualify, many still do not) and cheaper
        $share = $qualifying / $n;
        $keys = array_keys($candidates);
        $recommended = $share >= 0.2 && $share <= 0.8 && $candidates[$keys[1]]['cost'] < $candidates[$keys[0]]['cost'] ? $keys[1] : $keys[0];

        $result = [];
        foreach ($candidates as $label => $c) {
            $after = $paid - $c['cost'];
            $perOrder = $after / $n;
            $result[] = [
                'offer' => $label,
                'recommended' => $label === $recommended,
                'setup' => $c['setup'],
                'recorded_orders_that_would_qualify' => $c['qualifying'],
                'discount_per_week_on_recorded_orders_eur' => round($c['cost'] / 100 / $weeks, 2),
                'break_even_extra_orders_pct' => $perOrder > 0 ? round(100 * $c['cost'] / $perOrder / $n, 1) : null,
                'scenarios_assumed_extra_orders' => array_map(fn ($u) => [
                    'assumed_extra_orders_pct' => $u,
                    'paid_per_week_eur' => round($after * (100 + $u) / 100 / 100 / $weeks, 2),
                    'change_vs_today_per_week_eur' => round(($after * (100 + $u) / 100 - $paid) / 100 / $weeks, 2),
                ], self::UPLIFTS),
            ];
        }

        return [
            'target' => [
                'band' => $target['band'], 'hours' => self::BANDS[$target['band']][0].':00-'.self::BANDS[$target['band']][1].':00',
                'weekdays' => array_map(fn ($d) => self::WEEKDAYS[$d], $target['weekdays']),
                'why' => 'The service with the lower paid value per day, on the weekdays below its own average; all restaurants in scope together.',
            ],
            'today' => ['orders_per_week' => round($n / $weeks, 1), 'paid_per_week_eur' => round($paid / 100 / $weeks, 2), 'avg_ticket_eur' => self::avg($paid, $n)],
            'candidates' => $result,
            'limits' => 'Simulation on past orders, not a forecast: the extra orders are assumed (no price response is measured), orders moved from other hours are not modelled, only these two mechanics are compared, and paid value is not profit.',
        ];
    }

    private static function band(int $hour): string
    {
        foreach (self::BANDS as $name => [$from, $to]) {
            if ($from < $to ? $hour >= $from && $hour < $to : $hour >= $from || $hour < $to) {
                return $name;
            }
        }

        return 'night';
    }

    private static function cents(mixed $euros): int
    {
        return (int) round(((float) $euros) * 100);
    }

    private static function eur(int $cents): float
    {
        return round($cents / 100, 2);
    }

    private static function avg(int $cents, int $orders): ?float
    {
        return $orders ? round($cents / 100 / $orders, 2) : null;
    }
}
