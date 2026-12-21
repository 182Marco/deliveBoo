<?php

namespace App\Platform;

/**
 * How much a recommendation depends on single months (.claude/plans/PIANO_FEE_PIATTAFORMA.md): the same candidate month by month,
 * months far from the median ("anomalous": a plain ratio on the median, not a statistical test, config advisor.anomaly_ratio) and a
 * leave-one-month-out repetition of the choice. `stable` only when the choice does not move (more than advisor.stability_tolerance
 * grid steps in the same family) in any of the repetitions; with too few months or orders it is `insufficient_coverage`, never `stable`.
 */
final class FeeStability
{
    /**
     * @param array<string, array> $grid
     * @param array<string, array<string, array>> $leaveOut left-out month => candidate => criteria of the candidate without that month
     * @param array<string, array> $evals full-period evaluation of each candidate
     * @return array<string, mixed>
     */
    public static function analyse(FeeDataset $data, array $grid, array $leaveOut, string $chosenKey, array $evals, ?float $minMargin): array
    {
        $cfg = config('platform.advisor');
        $months = [];
        foreach ($data->months as $m) {
            $months[$m['month']]['orders'] = ($months[$m['month']]['orders'] ?? 0) + $m['orders'];
            $months[$m['month']]['turnover'] = ($months[$m['month']]['turnover'] ?? 0) + $m['turnover'];
        }
        ksort($months);
        $covered = array_keys(array_filter($months, fn ($m) => $m['orders'] >= $cfg['min_orders_per_month']));
        $short = array_values(array_diff(array_keys($months), $covered));
        $anomalous = self::anomalous($months, $covered, (float) $cfg['anomaly_ratio']);

        $chosen = $evals[$chosenKey];
        $perMonth = array_map(fn ($mo) => ['month' => $mo['month'], 'orders' => $mo['orders'], 'fees' => $mo['fees'], 'margin_per_order' => $mo['margin_per_order'],
            'meets_min_margin' => $minMargin === null ? null : ($mo['margin_per_order'] !== null && $mo['margin_per_order'] >= $minMargin), 'estimated' => $mo['estimated'],
            'anomalous' => in_array($mo['month'], $anomalous['months'], true), 'coverage' => in_array($mo['month'], $covered, true) ? 'sufficient' : 'insufficient'], $chosen['by_month']);

        $result = [
            'chosen' => $chosenKey,
            'months' => count($months),
            'months_with_sufficient_coverage' => count($covered),
            'months_with_insufficient_coverage' => $short,
            'anomalous_months' => $anomalous,
            'chosen_by_month' => $perMonth,
            'months_meeting_min_margin' => $chosen['constraints']['months_meeting_min_margin'],
        ];
        if (count($covered) < (int) $cfg['min_months']) {
            return $result + ['verdict' => 'insufficient_coverage', 'leave_one_month_out' => [], 'reason' => 'fewer months with enough orders than the minimum: stability cannot be assessed'];
        }

        $loo = [];
        $moves = [];
        foreach ($covered as $left) {
            $key = self::choose($leaveOut[$left]);
            $distance = self::distance($grid[$chosenKey], $grid[$key ?? $chosenKey]);
            $loo[] = ['left_out' => $left, 'choice' => $key, 'distance_from_overall_choice' => $distance === INF ? 'other_model' : $distance];
            if ($distance > (int) $cfg['stability_tolerance']) {
                $moves[] = $left;
            }
        }
        $verdict = $moves === [] ? 'stable' : 'period_dependent';

        return $result + ['verdict' => $verdict, 'leave_one_month_out' => $loo, 'months_that_change_the_choice' => $moves,
            'moving_months_are_anomalous' => $moves !== [] && count(array_diff($moves, $anomalous['months'])) === 0,
            'tolerance_grid_steps' => (int) $cfg['stability_tolerance']];
    }

    /** the best candidate that meets the constraints in a repetition (the same scoring as the overall choice) */
    private static function choose(array $raw): ?string
    {
        foreach (FeeAdvisor::rankRaw($raw) as $r) {
            if ($r['meets_constraints']) {
                return $r['key'];
            }
        }

        return null;
    }

    /** grid steps between two candidates of the same family; INF between different families */
    private static function distance(array $a, array $b): int|float
    {
        return $a['family'] === $b['family'] ? abs($a['index'] - $b['index']) : INF;
    }

    /** @return array{months: list<string>, rule: string} */
    private static function anomalous(array $months, array $covered, float $ratio): array
    {
        $orders = array_map(fn ($k) => $months[$k]['orders'], $covered);
        $turnover = array_map(fn ($k) => $months[$k]['turnover'], $covered);
        sort($orders);
        sort($turnover);
        $mo = FeeDataset::quantile($orders, 0.5);
        $mt = FeeDataset::quantile($turnover, 0.5);
        $out = [];
        foreach ($covered as $k) {
            if (($mo > 0 && abs($months[$k]['orders'] - $mo) / $mo > $ratio) || ($mt > 0 && abs($months[$k]['turnover'] - $mt) / $mt > $ratio)) {
                $out[] = $k;
            }
        }

        return ['months' => $out, 'rule' => "orders or turnover of the month differ from the median month by more than {$ratio} (a ratio, not a statistical test)"];
    }
}
