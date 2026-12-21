<?php

namespace App\Platform;

use App\Analytics\Archive;
use App\Analytics\OrderMetrics;
use App\Analytics\Period;
use App\Analytics\SqlBuckets;
use Illuminate\Support\Facades\DB;

/**
 * The orders the Strategic Pricing Advisor reasons on (.claude/plans/PIANO_FEE_PIATTAFORMA.md): the COMPLETED orders of a period,
 * grouped by restaurant and calendar month (UTC, like stats_monthly), read once so that every scenario is calculated on exactly the
 * same data. Months still in the detail keep the amount of each order (sorted); months frozen by the demo upkeep keep only their
 * number of orders and their turnover (Archive) and are flagged `estimated`: the amounts of single orders are never invented.
 * Nothing here depends on ids, counts or dates: it reads whatever the database holds at the moment of the call.
 */
final class FeeDataset
{
    /** @var list<array{id: int, month: string, orders: int, turnover: float, amounts: ?list<float>, estimated: bool, micro_orders: int, micro_value: float}> */
    public array $months = [];

    /** @var array<int, string> restaurant id => name */
    public array $names = [];

    private function __construct(public readonly Period $period, public readonly float $micro) {}

    public static function load(Period $period): self
    {
        $micro = (float) config('platform.advisor.micro_order_threshold');
        $data = new self($period, $micro);
        $month = SqlBuckets::period('month', 'o.created_at');
        $groups = [];
        foreach (OrderMetrics::orders($period)->whereRaw(OrderMetrics::COMPLETED)->whereNotNull('o.restaurant_id')
            ->selectRaw("o.restaurant_id AS id, {$month} AS month, o.price AS price")->orderBy('o.restaurant_id')->orderByRaw($month)->cursor() as $o) {
            $groups[(int) $o->id.'|'.$o->month][] = round((float) $o->price, 2);
        }
        foreach ($groups as $key => $amounts) {
            [$id, $m] = explode('|', $key, 2);
            sort($amounts);
            $small = array_filter($amounts, fn (float $a) => $a < $micro);
            $data->months[] = ['id' => (int) $id, 'month' => $m, 'orders' => count($amounts), 'turnover' => round(array_sum($amounts), 2), 'amounts' => $amounts,
                'estimated' => false, 'micro_orders' => count($small), 'micro_value' => round(array_sum($small), 2)];
        }
        foreach (Archive::restaurantMonths($period) as $r) {
            if ((int) $r['completed_orders'] === 0) {
                continue;
            }
            // frozen month: no amounts survive, so no micro-order split either (unknown, not zero: see micro_known)
            $data->months[] = ['id' => (int) $r['restaurant_id'], 'month' => (string) $r['month'], 'orders' => (int) $r['completed_orders'], 'turnover' => round((float) $r['completed_value'], 2),
                'amounts' => null, 'estimated' => true, 'micro_orders' => 0, 'micro_value' => 0.0];
        }
        usort($data->months, fn ($a, $b) => [$a['month'], $a['id']] <=> [$b['month'], $b['id']]);
        if ($data->months) {
            $data->names = DB::table('restaurants')->whereIn('id', array_values(array_unique(array_column($data->months, 'id'))))->pluck('name', 'id')->map(fn ($n) => (string) $n)->all();
        }

        return $data;
    }

    /** the same dataset restricted to some months (for the month by month and leave-one-month-out analyses) */
    public function onlyMonths(array $months): self
    {
        $copy = new self($this->period, $this->micro);
        $copy->names = $this->names;
        $copy->months = array_values(array_filter($this->months, fn ($m) => in_array($m['month'], $months, true)));

        return $copy;
    }

    /** @return list<string> the distinct months, ascending */
    public function monthKeys(): array
    {
        $keys = array_values(array_unique(array_column($this->months, 'month')));
        sort($keys);

        return $keys;
    }

    public function orders(): int
    {
        return array_sum(array_column($this->months, 'orders'));
    }

    public function turnover(): float
    {
        return round(array_sum(array_column($this->months, 'turnover')), 2);
    }

    public function restaurants(): int
    {
        return count(array_unique(array_column($this->months, 'id')));
    }

    public function isEmpty(): bool
    {
        return $this->months === [];
    }

    /** how many amounts of a sorted list are in [from, to) (to = null: no upper limit) */
    public static function countBetween(array $sorted, float $from, ?float $to): int
    {
        return max(0, ($to === null ? count($sorted) : self::lowerBound($sorted, $to)) - self::lowerBound($sorted, $from));
    }

    /** index of the first amount >= $x */
    private static function lowerBound(array $sorted, float $x): int
    {
        $lo = 0;
        $hi = count($sorted);
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            if ($sorted[$mid] < $x) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }

        return $lo;
    }

    /** every order amount of the detail months, sorted (for the quantiles that suggest thresholds) */
    public function amounts(): array
    {
        $all = [];
        foreach ($this->months as $m) {
            if ($m['amounts'] !== null) {
                array_push($all, ...$m['amounts']);
            }
        }
        sort($all);

        return $all;
    }

    /** value at quantile q (0..1) of a sorted list, nearest rank */
    public static function quantile(array $sorted, float $q): ?float
    {
        return $sorted === [] ? null : (float) $sorted[(int) max(0, min(count($sorted) - 1, ceil($q * count($sorted)) - 1))];
    }
}
