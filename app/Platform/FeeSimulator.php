<?php

namespace App\Platform;

use App\Analytics\OrderMetrics;
use App\Analytics\SqlBuckets;
use App\PlatformFeeSetting;
use Illuminate\Support\Facades\DB;

/**
 * Accounting simulation of platform fees on the data present (.claude/plans/PIANO_FEE_PIATTAFORMA.md): what the fees WOULD have
 * been on the same completed orders, never a forecast of what customers or restaurants would do. Every scenario goes through
 * FeeSchedule (the same rules as the dashboards, cap included), over the same FeeDataset. The "margin" is the fees minus the
 * simulated delivery cost (config platform.simulated_delivery_cost) of every completed order: it is NOT a profit, other costs
 * are not available. Months frozen by the demo upkeep keep no order amounts: their fixed part is an estimate and is flagged.
 */
final class FeeSimulator
{
    /**
     * The cap and the margin of one schedule: the schedule's own values, unless the caller (the Advisor) imposes the ones of this run.
     * The saved configuration is always evaluated with its own cap and margin, never with the ones of a proposal.
     */
    public function __construct(private FeeDataset $data, private ?float $minMargin = null, private ?float $cap = null) {}

    /** the schedule with the cap and the margin in force for this simulation: the Advisor's own, when it imposes them */
    private function effective(FeeSchedule $s): FeeSchedule
    {
        if ($this->cap === null && $this->minMargin === null) {
            return $s;
        }

        return new FeeSchedule($s->model, $s->fixed, $s->progressive, $this->cap ?? $s->maxEffectiveRate,
            $this->minMargin ?? $s->minMarginPerOrder, $s->legacyRate());
    }

    /**
     * The percentage reference: $rate of each completed order, WITHOUT the cap. It is the comparison the Advisor states next to a
     * configuration that is not the percentage one (PIANO_FEE_UX I4: "percentuale di riferimento", never shown as the active model).
     */
    public static function percentageSchedule(float $rate): FeeSchedule
    {
        return new FeeSchedule(PlatformFeeSetting::LEGACY, [], [], null, null, $rate);
    }

    /** @param list<array{from: float, to: ?float, value: float}> $fixed @param list<array{from: float, to: ?float, value: float}> $progressive */
    public static function schedule(string $model, array $fixed = [], array $progressive = [], ?float $cap = null, ?float $margin = null, ?float $rate = null): FeeSchedule
    {
        return new FeeSchedule($model, $fixed, $progressive, $cap, $margin, $rate ?? FeeSchedule::DEFAULT_RATE);
    }

    /**
     * The numbers of one schedule on the dataset.
     *
     * @return array<string, mixed>
     */
    public function evaluate(FeeSchedule $s, ?array $months = null, ?array $rowFees = null): array
    {
        $s = $this->effective($s);
        $delivery = (float) config('platform.simulated_delivery_cost');
        $fees = 0.0;
        $estimatedFees = 0.0;
        $orders = 0;
        $turnover = 0.0;
        $byRestaurant = [];
        $monthly = [];
        $capHits = 0;
        $capLoss = 0.0;
        $boundMonths = 0;
        $cap = $s->maxEffectiveRate;
        $microBelowCost = 0;
        $microOrders = 0;
        $microFee = 0.0;
        $rows = 0;
        foreach ($this->rowIndexes($months) as $i) {
            $m = $this->data->months[$i];
            $rows++;
            [$raw, $fee, $below] = $rowFees[$i] ?? $this->monthFees($s, $m);
            // the cap BINDS when the fee before the cap is above it: the fee is cut and the loss reported (one rule, every model)
            if ($cap !== null && $m['turnover'] > 0 && $raw > round($m['turnover'] * $cap, 2)) {
                $boundMonths++;
            }
            if ($raw > $fee) {
                $capHits++;
                $capLoss += $raw - $fee;
            }
            $fees += $fee;
            $estimatedFees += $m['estimated'] ? $fee : 0;
            $orders += $m['orders'];
            $turnover += $m['turnover'];
            $r = &$byRestaurant[$m['id']];
            $r ??= ['id' => $m['id'], 'fees' => 0.0, 'turnover' => 0.0, 'orders' => 0];
            $r['fees'] += $fee;
            $r['turnover'] += $m['turnover'];
            $r['orders'] += $m['orders'];
            unset($r);
            $mo = &$monthly[$m['month']];
            $mo ??= ['month' => $m['month'], 'fees' => 0.0, 'orders' => 0, 'turnover' => 0.0, 'estimated' => false];
            $mo['fees'] += $fee;
            $mo['orders'] += $m['orders'];
            $mo['turnover'] += $m['turnover'];
            $mo['estimated'] = $mo['estimated'] || $m['estimated'];
            unset($mo);
            // micro-orders: with a fixed part the fee of each is known; otherwise the fee of the month is allocated pro rata of value (declared)
            $microOrders += $m['micro_orders'];
            if ($m['amounts'] !== null && $m['micro_orders'] > 0) {
                $microFee += $m['turnover'] > 0 ? $fee * ($m['micro_value'] / $m['turnover']) : 0;
                $microBelowCost += $below;
            }
        }
        $fees = round($fees, 2);
        $cost = round($delivery * $orders, 2);
        $margin = round($fees - $cost, 2);
        $perOrder = $orders > 0 ? round($margin / $orders, 4) : null;
        foreach ($monthly as &$mo) {
            $mo['fees'] = round($mo['fees'], 2);
            $mo['margin_per_order'] = $mo['orders'] > 0 ? round(($mo['fees'] - $delivery * $mo['orders']) / $mo['orders'], 4) : null;
            $mo['turnover'] = round($mo['turnover'], 2);
        }
        unset($mo);
        ksort($monthly);
        foreach ($byRestaurant as &$r) {
            $r['fees'] = round($r['fees'], 2);
            $r['turnover'] = round($r['turnover'], 2);
            $r['effective_rate'] = $r['turnover'] > 0 ? round($r['fees'] / $r['turnover'], 4) : null;
        }
        unset($r);

        return [
            'model' => $s->effectiveModel(),
            'fees' => $fees,
            'estimated_fees' => round($estimatedFees, 2),
            'orders' => $orders,
            'turnover' => round($turnover, 2),
            'simulated_delivery_cost' => $cost,
            'margin_after_simulated_delivery_cost' => $margin,
            'margin_per_order' => $perOrder,
            'avg_fee_per_order' => $orders > 0 ? round($fees / $orders, 4) : null,
            'effective_rate' => $turnover > 0 ? round($fees / $turnover, 4) : null,
            'restaurant_months' => $rows,
            'cap' => ['limit' => $cap, 'enforced' => $cap !== null, 'months_capped' => $boundMonths, 'hit_months' => $capHits,
                'revenue_lost_to_cap' => round($capLoss, 2)],
            'micro_orders' => ['count' => $microOrders, 'threshold' => $this->data->micro, 'fixed_fee_below_delivery_cost' => $microBelowCost, 'fee_allocated' => round($microFee, 2)],
            'by_restaurant' => $byRestaurant,
            'by_month' => array_values($monthly),
            'constraints' => $this->constraints($s, $perOrder, $monthly, $delivery),
        ];
    }

    /**
     * The additive part of an evaluation (one or several months), small enough to keep one per candidate and month.
     *
     * @return array{fees: float, orders: int, turnover: float, micro: int, below: int, above: int, by: array<int, array{0: float, 1: float}>}
     */
    public static function tally(array $eval): array
    {
        $by = [];
        foreach ($eval['by_restaurant'] as $id => $r) {
            $by[$id] = [$r['fees'], $r['turnover']];
        }

        return ['fees' => $eval['fees'], 'orders' => $eval['orders'], 'turnover' => $eval['turnover'], 'micro' => $eval['micro_orders']['count'],
            'below' => $eval['micro_orders']['fixed_fee_below_delivery_cost'], 'by' => $by];
    }

    /** the tally of everything except one month, from the tally of everything and the one of that month */
    public static function tallyWithout(array $total, array $part): array
    {
        $out = $total;
        foreach (['fees', 'orders', 'turnover', 'micro', 'below'] as $k) {
            $out[$k] = $total[$k] - $part[$k];
        }
        foreach ($part['by'] as $id => [$fees, $turnover]) {
            $out['by'][$id] = [$total['by'][$id][0] - $fees, $total['by'][$id][1] - $turnover];
        }

        return $out;
    }

    /**
     * The numbers a candidate is judged on, from its tally: whether it meets the constraints, and the four criteria of the ranking
     * (revenue, rate paid by the small restaurants, share of the fees paid by the top 3, micro-orders whose fixed fee does not cover the delivery cost).
     *
     * @return array{meets: bool, revenue: float, small_burden: float, top_dependence: float, micro_cost: float}
     */
    public function criteria(array $tally, array $groups): array
    {
        $delivery = (float) config('platform.simulated_delivery_cost');
        $perOrder = $tally['orders'] > 0 ? round(($tally['fees'] - $delivery * $tally['orders']) / $tally['orders'], 4) : null;
        // the cap needs no check here: it cuts the fee of every month, so a candidate cannot exceed it
        $meets = ! ($this->minMargin !== null && ($perOrder === null || $perOrder < $this->minMargin));
        $smallFees = 0.0;
        $smallTurnover = 0.0;
        $fees = [];
        foreach ($tally['by'] as $id => [$f, $t]) {
            $fees[] = $f;
            if (($groups[$id] ?? 'small') === 'small') {
                $smallFees += $f;
                $smallTurnover += $t;
            }
        }
        rsort($fees);
        $total = array_sum($fees);

        return ['meets' => $meets, 'revenue' => round($tally['fees'], 2), 'small_burden' => -($smallTurnover > 0 ? $smallFees / $smallTurnover : 0.0),
            'top_dependence' => -($total > 0 ? array_sum(array_slice($fees, 0, 3)) / $total : 0.0), 'micro_cost' => -($tally['micro'] > 0 ? $tally['below'] / $tally['micro'] : 0.0)];
    }

    /** @var array<string, list<int>>|null row numbers of each month of the dataset */
    private ?array $byMonth = null;

    /** @return list<int> the rows of the dataset that belong to these months (null = all) */
    private function rowIndexes(?array $months): array
    {
        if ($months === null) {
            return array_keys($this->data->months);
        }
        if ($this->byMonth === null) {
            $this->byMonth = [];
            foreach ($this->data->months as $i => $m) {
                $this->byMonth[$m['month']][] = $i;
            }
        }
        $rows = [];
        foreach ($months as $month) {
            array_push($rows, ...($this->byMonth[$month] ?? []));
        }

        return $rows;
    }

    /**
     * The sum of evaluations made on different months (each of them one month): the same result as evaluating all the months
     * together, without visiting the rows again. Used by the leave-one-month-out analysis.
     *
     * @param list<array<string, mixed>> $parts
     * @return array<string, mixed>
     */
    public function merge(FeeSchedule $s, array $parts): array
    {
        $s = $this->effective($s); // the same cap and margin as evaluate(): the merged evaluation is the evaluation of all the months
        $delivery = (float) config('platform.simulated_delivery_cost');
        $sum = fn (string $key) => array_sum(array_column($parts, $key));
        $fees = round($sum('fees'), 2);
        $orders = (int) $sum('orders');
        $margin = round($fees - round($delivery * $orders, 2), 2);
        $perOrder = $orders > 0 ? round($margin / $orders, 4) : null;
        $byRestaurant = [];
        $monthly = [];
        foreach ($parts as $part) {
            foreach ($part['by_restaurant'] as $id => $r) {
                $x = &$byRestaurant[$id];
                $x ??= ['id' => $id, 'fees' => 0.0, 'turnover' => 0.0, 'orders' => 0];
                $x['fees'] += $r['fees'];
                $x['turnover'] += $r['turnover'];
                $x['orders'] += $r['orders'];
                unset($x);
            }
            foreach ($part['by_month'] as $mo) {
                $monthly[$mo['month']] = $mo;
            }
        }
        foreach ($byRestaurant as &$r) {
            $r['fees'] = round($r['fees'], 2);
            $r['turnover'] = round($r['turnover'], 2);
            $r['effective_rate'] = $r['turnover'] > 0 ? round($r['fees'] / $r['turnover'], 4) : null;
        }
        unset($r);

        return [
            'model' => $s->effectiveModel(), 'fees' => $fees, 'orders' => $orders, 'turnover' => round($sum('turnover'), 2),
            'margin_after_simulated_delivery_cost' => $margin, 'margin_per_order' => $perOrder, 'restaurant_months' => (int) $sum('restaurant_months'),
            'micro_orders' => ['count' => array_sum(array_map(fn ($p) => $p['micro_orders']['count'], $parts)),
                'fixed_fee_below_delivery_cost' => array_sum(array_map(fn ($p) => $p['micro_orders']['fixed_fee_below_delivery_cost'], $parts))],
            'by_restaurant' => $byRestaurant, 'by_month' => array_values($monthly),
            'constraints' => $this->constraints($s, $perOrder, $monthly, $delivery),
        ];
    }

    /**
     * The fee of every restaurant-month of the dataset under a schedule, calculated once so that many subsets of months can be
     * summed without repeating the work (leave-one-month-out).
     *
     * @return list<array{0: float, 1: float, 2: int}>
     */
    public function rowFees(FeeSchedule $s): array
    {
        $uncapped = new FeeSchedule($s->model, $s->fixed, $s->progressive, null, null, $s->legacyRate());

        return array_map(fn ($m) => $this->monthFees($s, $m, $uncapped), $this->data->months);
    }

    /**
     * The fee of one restaurant-month: [fee before the cap, fee applied, micro-orders whose fixed fee does not cover the simulated
     * delivery cost]. The fixed part is the number of orders in each bracket times its fee (the amounts are sorted, so a binary
     * search counts them): the same sum FeeSchedule::fixedFor gives order by order, without visiting every order.
     *
     * @return array{0: float, 1: float, 2: int}
     */
    private function monthFees(FeeSchedule $s, array $m, ?FeeSchedule $uncapped = null): array
    {
        $fixed = 0.0;
        $microBelow = 0;
        if ($s->usesFixed()) {
            if ($m['amounts'] !== null) {
                $delivery = (float) config('platform.simulated_delivery_cost');
                foreach ($s->fixed as $b) {
                    $value = round($b['value'], 2);
                    $fixed += $value * FeeDataset::countBetween($m['amounts'], $b['from'], $b['to']);
                    if ($value < $delivery) {
                        $microBelow += FeeDataset::countBetween($m['amounts'], $b['from'], $b['to'] === null ? $this->data->micro : min($b['to'], $this->data->micro));
                    }
                }
            } else {
                $fixed = $m['orders'] * $s->fixedFor($m['orders'] > 0 ? $m['turnover'] / $m['orders'] : 0.0);
            }
        }
        // the schedule without the cap, then the cap (the one of the scenario, or of the admin settings)
        $uncapped ??= new FeeSchedule($s->model, $s->fixed, $s->progressive, null, null, $s->legacyRate());
        $raw = $uncapped->monthFee($m['turnover'], round($fixed, 2));
        // the cap of FeeSchedule::capped(), the same rule for every model
        return [$raw, $s->capped($raw, $m['turnover']), $microBelow];
    }

    /** @return array<string, mixed> */
    private function constraints(FeeSchedule $s, ?float $perOrder, array $monthly, float $delivery): array
    {
        $cap = $s->maxEffectiveRate;
        $violations = [];
        $monthsMeeting = null;
        $margin = $s->minMarginPerOrder;
        if ($margin !== null) {
            if ($perOrder === null || $perOrder < $margin) {
                $violations[] = ['constraint' => 'min_margin_per_order', 'limit' => $margin, 'value' => $perOrder];
            }
            $monthsMeeting = count(array_filter($monthly, fn ($mo) => $mo['margin_per_order'] !== null && $mo['margin_per_order'] >= $margin));
        }

        return ['meets_constraints' => $violations === [], 'violations' => $violations, 'months_meeting_min_margin' => $monthsMeeting, 'months' => count($monthly),
            'cap_enforced' => $cap !== null];
    }

    /** true when the cap and the minimum margin cannot both hold on this data */
    public function incompatible(): bool
    {
        $avg = $this->data->orders() > 0 ? $this->data->turnover() / $this->data->orders() : 0.0;

        return FeeSchedule::incompatible($this->cap, $this->minMargin, $avg, (float) config('platform.simulated_delivery_cost'));
    }

    /**
     * Compares candidates with a BASELINE: the configuration really saved by the administrator (default: the percentage commission of the
     * config, only when no baseline is given). Every delta is against the baseline; the percentage reference is added as a
     * separate, labelled scenario when the baseline is not the percentage commission.
     *
     * @param array<string, FeeSchedule> $candidates name => schedule
     * @return array<string, mixed>
     */
    public function compare(array $candidates, ?FeeSchedule $baseline = null): array
    {
        // the baseline is the saved configuration unless the caller gives one: never a constant
        $baseline ??= FeeSchedule::load();
        $base = $this->evaluate($baseline);
        $groups = $this->groups();
        $out = ['baseline' => $base + ['label' => $baseline->label()], 'incompatible_constraints' => $this->incompatible()];
        $out['baseline']['by_group'] = $this->byGroup($base['by_restaurant'], $groups);
        if ($baseline->effectiveModel() !== PlatformFeeSetting::LEGACY) {
            $reference = $this->evaluate(self::percentageSchedule($baseline->legacyRate()));
            $out['percentage_reference'] = ['label' => 'reference percentage, without cap', 'rate' => $baseline->legacyRate(), 'fees' => $reference['fees'],
                'effective_rate' => $reference['effective_rate'], 'delta_vs_baseline' => round($reference['fees'] - $base['fees'], 2)];
        }
        foreach ($candidates as $name => $s) {
            $e = $this->evaluate($s);
            $e['delta_vs_baseline'] = [
                'fees' => round($e['fees'] - $base['fees'], 2),
                'fees_pct' => $base['fees'] > 0 ? round(($e['fees'] - $base['fees']) / $base['fees'], 4) : null,
            ];
            $e['delta_revenue'] = $e['delta_vs_baseline']['fees'];
            $e['by_group'] = $this->byGroup($e['by_restaurant'], $groups);
            $e['top_dependence'] = self::topShares($e['by_restaurant'], 'fees');
            $e['restaurants_vs_baseline'] = $this->winnersAndLosers($e['by_restaurant'], $base['by_restaurant']);
            $e['top_contributors_impact'] = $this->topContributors($base['by_restaurant'], $e['by_restaurant']);
            unset($e['by_restaurant']);
            $out[$name] = $e;
        }
        $out['baseline']['top_dependence'] = self::topShares($base['by_restaurant'], 'fees');
        unset($out['baseline']['by_restaurant']);

        return $out;
    }

    /** the biggest payers of the baseline and what the candidate changes for each of them (the restaurants that matter most) */
    private function topContributors(array $baseline, array $scenario, int $limit = 5): array
    {
        uasort($baseline, fn ($x, $y) => $y['fees'] <=> $x['fees']);
        $rows = [];
        foreach (array_slice($baseline, 0, $limit, true) as $id => $r) {
            $fees = (float) ($scenario[$id]['fees'] ?? 0.0);
            $rows[] = ['restaurant_id' => $id, 'name' => $this->data->names[$id] ?? null, 'baseline_fees' => round($r['fees'], 2),
                'candidate_fees' => round($fees, 2), 'delta' => round($fees - $r['fees'], 2)];
        }

        return $rows;
    }

    /** small / medium / large = terciles of the median monthly turnover of each restaurant in this dataset (the definition is reported with the numbers) */
    public function groups(): array
    {
        $by = [];
        foreach ($this->data->months as $m) {
            $by[$m['id']][] = $m['turnover'];
        }
        $med = [];
        foreach ($by as $id => $v) {
            sort($v);
            $med[$id] = FeeDataset::quantile($v, 0.5);
        }
        asort($med);
        $ids = array_keys($med);
        $n = count($ids);
        $groups = [];
        foreach ($ids as $i => $id) {
            $groups[$id] = $i < $n / 3 ? 'small' : ($i < 2 * $n / 3 ? 'medium' : 'large');
        }

        return $groups;
    }

    /** @return array<string, array{restaurants: int, fees: float, turnover: float, effective_rate: ?float}> */
    private function byGroup(array $byRestaurant, array $groups): array
    {
        $out = ['small' => ['restaurants' => 0, 'fees' => 0.0, 'turnover' => 0.0], 'medium' => ['restaurants' => 0, 'fees' => 0.0, 'turnover' => 0.0], 'large' => ['restaurants' => 0, 'fees' => 0.0, 'turnover' => 0.0]];
        foreach ($byRestaurant as $id => $r) {
            $g = $groups[$id] ?? 'small';
            $out[$g]['restaurants']++;
            $out[$g]['fees'] += $r['fees'];
            $out[$g]['turnover'] += $r['turnover'];
        }
        foreach ($out as &$g) {
            $g['fees'] = round($g['fees'], 2);
            $g['turnover'] = round($g['turnover'], 2);
            $g['effective_rate'] = $g['turnover'] > 0 ? round($g['fees'] / $g['turnover'], 4) : null;
        }

        return $out;
    }

    /** share of the fees that comes from the biggest payers */
    public static function topShares(array $byRestaurant, string $key): array
    {
        $v = array_column($byRestaurant, $key);
        rsort($v);
        $total = array_sum($v);
        $share = fn (int $n) => $total > 0 ? round(array_sum(array_slice($v, 0, $n)) / $total, 4) : null;

        return ['top1' => $share(1), 'top3' => $share(3), 'top5' => $share(5)];
    }

    /** @return array{pay_more: list<array>, pay_less: list<array>} */
    private function winnersAndLosers(array $scenario, array $baseline, int $limit = 5): array
    {
        $rows = [];
        foreach ($scenario as $id => $r) {
            $delta = round($r['fees'] - ($baseline[$id]['fees'] ?? 0.0), 2);
            $rows[] = ['restaurant_id' => $id, 'name' => $this->data->names[$id] ?? null, 'delta' => $delta,
                'delta_pct' => ($baseline[$id]['fees'] ?? 0) > 0 ? round($delta / $baseline[$id]['fees'], 4) : null, 'effective_rate' => $r['effective_rate']];
        }
        usort($rows, fn ($x, $y) => $y['delta'] <=> $x['delta']);

        // the counts are over ALL the restaurants; the lists are the biggest moves only
        return ['count_more' => count(array_filter($rows, fn ($r) => $r['delta'] > 0)), 'count_less' => count(array_filter($rows, fn ($r) => $r['delta'] < 0)),
            'pay_more' => array_values(array_filter(array_slice($rows, 0, $limit), fn ($r) => $r['delta'] > 0)),
            'pay_less' => array_values(array_filter(array_slice(array_reverse($rows), 0, $limit), fn ($r) => $r['delta'] < 0))];
    }

    /**
     * Orders and value by service band (Zurich time) and by cuisine: facts of the dataset, so the admin can see where a fee would weigh.
     * A restaurant with several cuisines counts in each of them.
     *
     * @return array{bands: list<array>, cuisines: list<array>}
     */
    public function profile(): array
    {
        $day = SqlBuckets::weekday('o.created_at');
        $hour = SqlBuckets::hour('o.created_at');
        $bands = [];
        foreach (OrderMetrics::orders($this->data->period)->whereRaw(OrderMetrics::COMPLETED)->selectRaw("{$day} AS d, {$hour} AS h, COUNT(*) AS n, SUM(o.price) AS v")->groupByRaw("{$day}, {$hour}")->get() as $c) {
            $band = ((int) $c->h >= 11 && (int) $c->h < 15) ? 'lunch' : (((int) $c->h >= 17 && (int) $c->h < 23) ? 'dinner' : 'other');
            $key = $band.'|'.((int) $c->d >= 5 ? 'weekend' : 'weekday');
            $bands[$key] ??= ['band' => $band, 'days' => (int) $c->d >= 5 ? 'weekend' : 'weekday', 'orders' => 0, 'value' => 0.0];
            $bands[$key]['orders'] += (int) $c->n;
            $bands[$key]['value'] += (float) $c->v;
        }
        $cuisines = OrderMetrics::orders($this->data->period)->whereRaw(OrderMetrics::COMPLETED)
            ->join('restaurant_type as rt', 'rt.restaurant_id', '=', 'o.restaurant_id')->join('types as t', 't.id', '=', 'rt.type_id')
            ->selectRaw('t.name AS cuisine, COUNT(*) AS n, SUM(o.price) AS v')->groupBy('t.name')->orderByRaw('SUM(o.price) DESC')->get()
            ->map(fn ($c) => ['cuisine' => (string) $c->cuisine, 'orders' => (int) $c->n, 'value' => round((float) $c->v, 2)])->all();

        return ['bands' => array_values(array_map(fn ($b) => [...$b, 'value' => round($b['value'], 2)], $bands)), 'cuisines' => $cuisines];
    }

    /**
     * Sensitivity with EXPLICIT hypotheses of the admin: "if this share of the micro-orders disappeared". An hypothetical scenario, not a forecast.
     *
     * @return array<string, mixed>
     */
    public function sensitivity(FeeSchedule $s, float $microDisappearShare): array
    {
        $share = max(0.0, min(1.0, $microDisappearShare));
        $base = $this->evaluate($s);
        $kept = clone $this->data;
        $kept->months = array_map(function ($m) use ($share) {
            if ($m['amounts'] === null || $m['micro_orders'] === 0) {
                return $m;
            }
            $drop = (int) floor($m['micro_orders'] * $share);
            $amounts = array_slice($m['amounts'], $drop);
            $micro = $this->data->micro;
            $left = array_filter($amounts, fn ($a) => $a < $micro);

            return [...$m, 'amounts' => $amounts, 'orders' => count($amounts), 'turnover' => round(array_sum($amounts), 2),
                'micro_orders' => count($left), 'micro_value' => round(array_sum($left), 2)];
        }, $this->data->months);
        $after = (new self($kept, $this->minMargin, $this->cap))->evaluate($s);

        return ['hypothesis' => ['micro_orders_disappearing_share' => $share], 'kind' => 'hypothetical_scenario_not_a_forecast',
            'fees_before' => $base['fees'], 'fees_after' => $after['fees'], 'delta' => round($after['fees'] - $base['fees'], 2),
            'margin_after_before' => $base['margin_after_simulated_delivery_cost'], 'margin_after_after' => $after['margin_after_simulated_delivery_cost']];
    }
}
