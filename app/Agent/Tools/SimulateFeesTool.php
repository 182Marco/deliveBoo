<?php

namespace App\Agent\Tools;

use App\Agent\Sql\Actor;
use App\Analytics\Period;
use App\Platform\FeeAdvisor;

/**
 * Strategic Pricing Advisor for the administrator (.claude/plans/PIANO_FEE_PIATTAFORMA.md). The model passes only a period and
 * explicit hypotheses; the server runs the simulations on the data present (App\Platform\FeeAdvisor) and returns numbers the
 * model must report as they are: it never computes a fee itself. Read-only: it cannot change fees, constraints or restaurants.
 */
final class SimulateFeesTool
{
    public const NAME = 'simulate_fees';

    /** @return array{name: string, description: string, schema: array<string, mixed>} */
    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'description' => 'Fee advisor (admin only, read-only). Simulates platform fees on the COMPLETED orders already in the database and compares them with the BASELINE = the configuration saved by the administrator (never a hard-coded rate); the historic flat commission appears only as a labelled extra. Fixed brackets per order amount, progressive brackets on the monthly turnover of a restaurant, and combined. '
                .'The cap is enforced by cutting the fee of a restaurant in a month (cap.revenue_lost_to_cap, cap.months_capped); under the flat commission it is not enforced and is a violation. The minimum margin per order is a simulation parameter (after the simulated delivery cost), never a real profit. Each candidate reports delta_revenue against the baseline, restaurants_vs_baseline, top_contributors_impact, its warnings, and how much the choice depends on single months (stable / period_dependent / insufficient_coverage). '
                .'Use it for ANY question about which fees, thresholds, percentages or model to choose, revenue against the saved configuration, who pays more or less, dependence on the top restaurants. NEVER compute fees yourself and never use run_sql for this. '
                .'The result includes a "disclosure": keep its qualification (a simulation on past orders, not validated, not a forecast) in the answer. It is an accounting simulation, not a forecast: elasticity is not measurable.',
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'from' => ['type' => 'string', 'description' => 'First day of the period, YYYY-MM-DD (optional, default: 12 months back).'],
                    'to' => ['type' => 'string', 'description' => 'Last day of the period, YYYY-MM-DD (optional, default: today).'],
                    'max_effective_rate' => ['type' => 'number', 'description' => 'Cap on fee / monthly turnover of a restaurant as a fraction (0.2 = 20%). Optional: by default the one saved by the admin. Pass it only if the admin asks to try another value.'],
                    'min_margin_per_order' => ['type' => 'number', 'description' => 'Minimum margin per order in EUR after the simulated delivery cost. Optional: by default the one saved by the admin.'],
                    'micro_orders_disappear_share' => ['type' => 'number', 'description' => 'Sensitivity ONLY if the admin states the hypothesis: the share (0-1) of orders under the micro-order threshold that would disappear. The result is a hypothetical scenario, not a forecast.'],
                ],
                'additionalProperties' => false,
            ],
        ];
    }

    /** @return array{0: string, 1: bool} */
    public function execute(array $input, Actor $actor): array
    {
        if ($actor->level !== Actor::ADMIN) {
            return ['Unknown tool: '.self::NAME.'. Unknown tool.', true];
        }
        try {
            $options = [];
            foreach (['max_effective_rate' => [0.0001, 1.0], 'min_margin_per_order' => [0.0, 1000.0], 'micro_orders_disappear_share' => [0.0, 1.0]] as $key => [$lo, $hi]) {
                if (isset($input[$key])) {
                    if (! is_numeric($input[$key]) || (float) $input[$key] < $lo || (float) $input[$key] > $hi) {
                        return ["Invalid {$key}: it must be a number between {$lo} and {$hi}.", true];
                    }
                    $options[$key] = (float) $input[$key];
                }
            }
            $to = $this->day($input['to'] ?? null, now()->toDateString());
            $from = $this->day($input['from'] ?? null, now()->subMonths(12)->toDateString());
            if ($from === null || $to === null || $from > $to) {
                return ['Invalid period: use from and to as YYYY-MM-DD with from <= to.', true];
            }
            if (\Carbon\CarbonImmutable::parse($from)->diffInDays($to) > 1100) {
                return ['The period is longer than three years: ask for a shorter one.', true];
            }
            $options['micro_disappear_share'] = $options['micro_orders_disappear_share'] ?? null;
            $result = FeeAdvisor::run(Period::make($from, $to), $options);
        } catch (\Throwable $e) {
            report($e);

            return ['The fee simulation failed on the server. Say so and do not invent figures.', true];
        }

        return ['Simulation result (computed by the server on the data present now; report these figures as they are): '.json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION), false];
    }

    private function day(mixed $value, string $default): ?string
    {
        $value = $value ?? $default;
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) || ! checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
            return null;
        }

        return $value;
    }
}
