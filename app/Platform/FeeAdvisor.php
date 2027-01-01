<?php

namespace App\Platform;

use App\Analytics\Period;
use App\PlatformFeeSetting;
use App\PlatformFeeTier;

/**
 * Strategic Pricing Advisor (.claude/plans/PIANO_FEE_PIATTAFORMA.md): runs the accounting simulations, chooses candidates that
 * respect the admin's constraints and says how much the choice depends on single months. It is read-only and deterministic:
 * the language model only passes parameters and reports what comes back. Everything is computed on the dataset present at the
 * moment of the call (nothing is cached between requests), and every answer carries the declaration that a simulation is not a forecast of what customers or restaurants would do.
 */
final class FeeAdvisor
{
    private const FIXED_VALUES = [0.5, 0.75, 1.0, 1.25, 1.5, 2.0];

    private const PROGRESSIVE_RATES = [0.05, 0.10, 0.15, 0.20, 0.25];

    /**
     * @param array{min_margin_per_order?: ?float, max_effective_rate?: ?float, micro_disappear_share?: ?float} $options
     * @return array<string, mixed>
     */
    public static function run(Period $period, array $options = []): array
    {
        $cfg = config('platform.advisor');
        $saved = FeeSchedule::load();
        $minMargin = array_key_exists('min_margin_per_order', $options) && $options['min_margin_per_order'] !== null ? (float) $options['min_margin_per_order'] : $saved->minMarginPerOrder;
        $cap = array_key_exists('max_effective_rate', $options) && $options['max_effective_rate'] !== null ? (float) $options['max_effective_rate'] : $saved->maxEffectiveRate;

        $data = FeeDataset::load($period);
        $quality = DataQuality::assess($data);
        $base = [
            'status' => $quality['status'],
            'disclosure' => self::disclosure(),
            'quality' => $quality,
            'constraints' => ['max_effective_rate' => $cap, 'min_margin_per_order' => $minMargin, 'simulated_delivery_cost' => (float) config('platform.simulated_delivery_cost'),
                'margin_label' => 'margin after simulated delivery cost (not a profit: other costs are not available)'],
            'current_configuration' => ['model' => $saved->effectiveModel(), 'label' => $saved->label()],
            'parameters' => self::parameters($period, $options, $saved, $cap, $minMargin),
            'elasticity' => 'not measurable with the available data: no history of fees, abandoned carts or restaurant activations. Nothing in this answer forecasts customer or restaurant behaviour.',
        ];
        if ($quality['status'] !== 'ok') {
            return $base + ['recommendation' => null, 'note' => $quality['status'] === 'data_in_flux' ? 'The data is being refreshed right now: ask again in a few minutes.' : 'There are no completed orders in this period.'];
        }
        if ($quality['labels']['accounting_simulation'] !== DataQuality::SUFFICIENT) {
            return array_merge($base, ['status' => 'insufficient_data', 'recommendation' => null, 'note' => 'Too few completed orders or restaurants for a simulation: the facts are above.']);
        }

        $sim = new FeeSimulator($data, $minMargin, $cap);
        $grid = self::grid($data, $cap, (int) $cfg['max_grid'], $saved->legacyRate());
        $groups = $sim->groups();
        $months = $data->monthKeys();
        $covered = array_values(array_filter($months, fn ($m) => ($data->onlyMonths([$m])->orders()) >= (int) $cfg['min_orders_per_month']));
        $evals = [];
        $raw = [];
        $leaveOut = [];
        foreach ($grid as $key => $c) {
            $schedule = self::scheduleOf($c, $cap);
            $rowFees = $sim->rowFees($schedule);
            // one evaluation per month, summed: the whole period and every "all but one month" come from the same pieces
            $parts = [];
            foreach ($months as $month) {
                $parts[$month] = $sim->evaluate($schedule, [$month], $rowFees);
            }
            $evals[$key] = $sim->merge($schedule, array_values($parts));
            $total = FeeSimulator::tally($evals[$key]);
            $raw[$key] = $sim->criteria($total, $groups);
            foreach ($covered as $left) {
                $leaveOut[$left][$key] = $sim->criteria(FeeSimulator::tallyWithout($total, FeeSimulator::tally($parts[$left])), $groups);
            }
        }
        $ranking = self::rankRaw($raw);
        $feasible = array_values(array_filter($ranking, fn ($r) => $r['meets_constraints']));
        $chosen = array_slice($feasible, 0, 3);
        $out = $base + [
            'incompatible_constraints' => $sim->incompatible(),
            'grid' => ['candidates' => count($grid), 'limit' => (int) $cfg['max_grid']],
            'group_definition' => 'small / medium / large = terciles of the median monthly turnover of each restaurant in this dataset',
        ];
        if ($chosen === []) {
            // never relax a constraint in silence: show the closest candidate, marked as NOT conforming
            $closest = self::closest($evals, $minMargin);
            $out['recommendation'] = null;
            $out['note'] = 'No simulated scenario satisfies all the constraints'.($out['incompatible_constraints'] ? ' (the cap and the minimum margin cannot hold together on this data)' : '').'.';
            if ($closest !== null) {
                $out['closest_non_conforming'] = self::describe($sim, $grid[$closest], $cap, false, $saved);
            }
        } else {
            $out['recommendation'] = [];
            foreach ($chosen as $r) {
                $out['recommendation'][] = ['candidate' => self::describe($sim, $grid[$r['key']], $cap, true, $saved), 'criteria' => $r['criteria'], 'score' => $r['score']];
            }
            $out['stability'] = FeeStability::analyse($data, $grid, $leaveOut, $chosen[0]['key'], $evals, $minMargin);
        }
        if (($options['micro_disappear_share'] ?? null) !== null && $chosen !== []) {
            $c = $grid[$chosen[0]['key']];
            $out['sensitivity'] = $sim->sensitivity(self::scheduleOf($c, $cap), (float) $options['micro_disappear_share']);
        }
        $out['profile'] = $sim->profile();

        return $out;
    }

    /**
     * Where every number that shapes the simulation comes from, so that it can be reproduced and nothing is silently replaced:
     * the configuration saved by the admin (or the default percentage commission when NOTHING is saved: an empty admin_fee_settings is not an error),
     * each constraint (saved / stated in this request / none), the simulated delivery cost (a configured constant, never measured) and the period.
     *
     * @return array<string, mixed>
     */
    private static function parameters(Period $period, array $options, FeeSchedule $saved, ?float $cap, ?float $minMargin): array
    {
        $stored = PlatformFeeSetting::query()->exists();
        $source = fn (string $key, mixed $savedValue) => isset($options[$key]) ? 'stated in this request (a hypothesis, not the saved configuration)' : ($savedValue !== null ? 'saved by the admin' : 'none (no constraint)');

        return [
            'configuration' => [
                'source' => $stored ? ($saved->isFallback() ? 'saved, but not valid: the default percentage commission is applied' : 'saved by the admin') : 'default: no fee configuration has been saved (percentage commission)',
                'percentage_rate' => $saved->legacyRate(),
                'tiers' => ['fixed' => count($saved->fixed), 'progressive' => count($saved->progressive)],
            ],
            'max_effective_rate' => ['value' => $cap, 'source' => $source('max_effective_rate', $saved->maxEffectiveRate)],
            'min_margin_per_order' => ['value' => $minMargin, 'source' => $source('min_margin_per_order', $saved->minMarginPerOrder)],
            'simulated_delivery_cost' => ['value' => (float) config('platform.simulated_delivery_cost'), 'source' => 'configured constant (platform.simulated_delivery_cost): a simulated cost, not a measured one'],
            'micro_order_threshold' => ['value' => (float) config('platform.advisor.micro_order_threshold'), 'source' => 'configured constant'],
            'micro_orders_disappear_share' => ['value' => $options['micro_disappear_share'] ?? null, 'source' => ($options['micro_disappear_share'] ?? null) !== null ? 'stated in this request (a hypothesis)' : 'not used'],
            'period' => ['from' => $period->from->toDateString(), 'to' => $period->to->toDateString(), 'partial_months' => ! ($period->from->day === 1 && $period->to->isSameDay($period->to->endOfMonth())),
                'orders' => 'completed orders only (paid and delivered); cancelled, failed and pending are excluded; there are no refunds in the data; months are UTC calendar months'],
            'reproduce' => ['tool' => 'simulate_fees', 'input' => array_filter(['from' => $period->from->toDateString(), 'to' => $period->to->toDateString(), 'max_effective_rate' => $options['max_effective_rate'] ?? null, 'min_margin_per_order' => $options['min_margin_per_order'] ?? null, 'micro_orders_disappear_share' => $options['micro_disappear_share'] ?? null], fn ($v) => $v !== null)],
        ];
    }

    /** the declaration that goes with every answer */
    public static function disclosure(): string
    {
        return 'This is an accounting simulation on the historical orders of this database; it is not evidence of how customers or restaurants would react, and the fees proposed have not been commercially validated. '
            .'Scenarios are calculations on past orders, not forecasts.';
    }

    /**
     * Candidate fee structures, derived from the quantiles of the dataset (no fixed amounts or counts): fixed brackets, progressive
     * brackets and a few combinations, cut at max_grid.
     *
     * @return array<string, array{key: string, model: string, family: string, index: int, fixed: list<array>, progressive: list<array>, params: array}>
     */
    public static function grid(FeeDataset $d, ?float $cap, int $max, float $savedRate): array
    {
        // the percentage candidates come first and are never cut: they are few, and they are the saved rate and its neighbours
        $percent = self::percentCandidates($savedRate);
        $max = max(3, $max - count($percent));
        $amounts = $d->amounts();
        $avg = $d->orders() > 0 ? $d->turnover() / $d->orders() : 10.0;
        $t1 = self::nice(FeeDataset::quantile($amounts, 1 / 3) ?? $avg * 0.7);
        $t2 = max($t1 + 1, self::nice(FeeDataset::quantile($amounts, 2 / 3) ?? $avg * 1.3));
        $monthly = array_column($d->months, 'turnover');
        sort($monthly);
        $m1 = self::nice(FeeDataset::quantile($monthly, 1 / 3) ?? 1000.0, 100);
        $m2 = max($m1 + 100, self::nice(FeeDataset::quantile($monthly, 2 / 3) ?? 3000.0, 100));

        $fixedSets = [];
        $values = self::FIXED_VALUES;
        foreach ($values as $a) {
            foreach ($values as $b) {
                foreach ($values as $c) {
                    if ($a >= $b && $b >= $c) {
                        $fixedSets[] = [['from' => 0.0, 'to' => $t1, 'value' => $a], ['from' => $t1, 'to' => $t2, 'value' => $b], ['from' => $t2, 'to' => null, 'value' => $c]];
                    }
                }
            }
        }
        $progSets = [];
        foreach (self::PROGRESSIVE_RATES as $a) {
            foreach (self::PROGRESSIVE_RATES as $b) {
                foreach (self::PROGRESSIVE_RATES as $c) {
                    if ($a <= $b && $b <= $c) {
                        $progSets[] = [['from' => 0.0, 'to' => $m1, 'value' => $a], ['from' => $m1, 'to' => $m2, 'value' => $b], ['from' => $m2, 'to' => null, 'value' => $c]];
                    }
                }
            }
        }
        $grid = [];
        $add = function (string $model, string $family, int $i, array $fixed, array $prog) use (&$grid) {
            $key = $family.'#'.$i;
            $grid[$key] = ['key' => $key, 'model' => $model, 'family' => $family, 'index' => $i, 'fixed' => $fixed, 'progressive' => $prog,
                'params' => ['fixed' => array_column($fixed, 'value'), 'fixed_thresholds' => array_values(array_filter(array_column($fixed, 'to'), fn ($v) => $v !== null)),
                    'progressive' => array_column($prog, 'value'), 'progressive_thresholds' => array_values(array_filter(array_column($prog, 'to'), fn ($v) => $v !== null))]];
        };
        // the budget is split in three families, so that no family disappears when the grid is cut
        $share = max(3, intdiv($max, 3));
        $pick = fn (array $sets, int $n) => count($sets) <= $n ? $sets : array_values(array_intersect_key($sets, array_flip(array_map(fn ($k) => (int) floor($k * (count($sets) - 1) / max(1, $n - 1)), range(0, $n - 1)))));
        foreach ($pick($fixedSets, $share) as $i => $f) {
            $add(PlatformFeeSetting::FIXED, 'fixed', $i, $f, []);
        }
        foreach ($pick($progSets, $share) as $i => $p) {
            $add(PlatformFeeSetting::PROGRESSIVE, 'progressive', $i, [], $p);
        }
        $i = 0;
        foreach ($pick($fixedSets, 4) as $f) {
            foreach ($pick($progSets, max(1, intdiv($max - count($grid), 4))) as $p) {
                if (count($grid) >= $max) {
                    break 2;
                }
                // a combination: the fixed part is halved so that the two parts do not simply add up to a bigger commission
                $half = array_map(fn ($b) => [...$b, 'value' => round($b['value'] / 2, 2)], $f);
                $add(PlatformFeeSetting::COMBINED, 'combined', $i++, $half, $p);
            }
        }

        return [...$percent, ...array_slice($grid, 0, $max, true)];
    }

    /** multiples of the saved percentage (PIANO_FEE_UX I7): no fixed range, the rates follow the configuration that is saved */
    public const PERCENT_MULTIPLIERS = [0.5, 0.75, 1.0, 1.25, 1.5, 2.0];

    /**
     * The percentage candidates: the saved rate and the values around it, each rounded to a quarter of a percentage point, at most 100%.
     * Deterministic: the same saved rate gives the same candidates.
     *
     * @return array<string, array{key: string, model: string, family: string, index: int, fixed: list<array>, progressive: list<array>, rate: float, params: array}>
     */
    public static function percentCandidates(float $savedRate): array
    {
        $rates = [];
        foreach (self::PERCENT_MULTIPLIERS as $m) {
            $r = round(min(1.0, max(0.0025, $savedRate * $m)) / 0.0025) * 0.0025;
            $rates[(string) round($r, 4)] = round($r, 4);
        }
        ksort($rates, SORT_NUMERIC);
        $out = [];
        foreach (array_values($rates) as $i => $r) {
            $key = 'percentage#'.$i;
            $out[$key] = ['key' => $key, 'model' => PlatformFeeSetting::LEGACY, 'family' => 'percentage', 'index' => $i, 'fixed' => [], 'progressive' => [],
                'rate' => $r, 'params' => ['percentage' => $r, 'fixed' => [], 'fixed_thresholds' => [], 'progressive' => [], 'progressive_thresholds' => []]];
        }

        return $out;
    }

    private static function nice(float $x, int $step = 1): float
    {
        return (float) max($step, round($x / $step) * $step);
    }

    /**
     * Scores the candidates on the plan's criteria, each normalised between the candidates (1 = best): revenue against the saved
     * configuration, a light fee on the small restaurants, a low dependence on the top 3, few micro-orders that do not cover the simulated
     * delivery cost. Weights are explicit hypotheses in config platform.advisor.weights. Revenue is only one of the four.
     * The ranking is among ALL candidates: the feasible ones are the best of those that meet the constraints.
     *
     * @param array<string, array{meets: bool, revenue: float, small_burden: float, top_dependence: float, micro_cost: float}> $raw
     * @return list<array{key: string, meets_constraints: bool, score: float, criteria: array}>
     */
    public static function rankRaw(array $raw): array
    {
        $w = config('platform.advisor.weights');
        $span = [];
        foreach (array_keys($w) as $c) {
            $v = array_column($raw, $c);
            $span[$c] = [min($v), max($v)];
        }
        $out = [];
        foreach ($raw as $key => $r) {
            $score = 0.0;
            $criteria = [];
            foreach ($w as $c => $weight) {
                [$lo, $hi] = $span[$c];
                $n = $hi > $lo ? ($r[$c] - $lo) / ($hi - $lo) : 1.0;
                $criteria[$c] = round($n, 3);
                $score += $weight * $n;
            }
            $out[] = ['key' => (string) $key, 'meets_constraints' => $r['meets'], 'score' => round($score, 4), 'criteria' => $criteria];
        }
        usort($out, fn ($a, $b) => [$b['score'], $a['key']] <=> [$a['score'], $b['key']]);

        return $out;
    }

    /** the candidate whose violations are smallest (only used to show how far from the constraints the data is) */
    private static function closest(array $evals, ?float $minMargin): ?string
    {
        $best = null;
        $bestGap = INF;
        foreach ($evals as $key => $e) {
            $gap = 0.0;
            foreach ($e['constraints']['violations'] as $v) {
                $gap += $v['constraint'] === 'min_margin_per_order' ? max(0.0, ($v['limit'] - ($v['value'] ?? 0.0))) : $v['restaurant_months_above'] / max(1, $e['restaurant_months']);
            }
            if ($gap < $bestGap) {
                $bestGap = $gap;
                $best = $key;
            }
        }

        return $best;
    }

    /**
     * A candidate with its numbers against the BASELINE (the configuration saved by the administrator), the percentage reference
     * when it is different, and the warnings of its brackets (they never block).
     */
    private static function describe(FeeSimulator $sim, array $c, ?float $cap, bool $conforming, FeeSchedule $baseline): array
    {
        $cmp = $sim->compare(['candidate' => self::scheduleOf($c, $cap)], $baseline);
        $warnings = [...FeeConfigValidator::warnings(PlatformFeeTier::FIXED, $c['fixed'], $cap), ...FeeConfigValidator::warnings(PlatformFeeTier::PROGRESSIVE, $c['progressive'], $cap)];

        return ['key' => $c['key'], 'model' => $c['model'], 'conforming' => $conforming, 'brackets' => ['fixed' => $c['fixed'], 'progressive' => $c['progressive']],
            'warnings' => array_column($warnings, 'message'), 'baseline' => $cmp['baseline'], 'percentage_reference' => $cmp['percentage_reference'] ?? null,
            'result' => $cmp['candidate']];
    }

    /** @return list<array{from: float, to: ?float, value: float}> */
    public static function scheduleOf(array $c, ?float $cap): FeeSchedule
    {
        return FeeSimulator::schedule($c['model'], $c['fixed'], $c['progressive'], $cap, null, $c['rate'] ?? null);
    }
}
