<?php

namespace App\Agent\Tools;

use App\Agent\Sql\Actor;
use App\Analytics\Period;
use App\Platform\Concentration;
use App\Platform\DataQuality;

/** Administrator only, read-only: how concentrated the platform's turnover is (App\Platform\Concentration). The model reports the figures, it never ranks or divides. */
final class PartnerConcentrationTool
{
    public const NAME = 'partner_concentration';

    /** @return array{name: string, description: string, schema: array<string, mixed>} */
    public static function definition(): array
    {
        return [
            'name' => self::NAME,
            'description' => 'Partner concentration and dependency (admin only, read-only), computed by the server on COMPLETED orders (frozen months included): gmv and orders per restaurant, share of each, top 1/3/5/10 and top-10% share, HHI, '
                .'segments by size (top 10% / next 40% / bottom 50% of restaurants) with orders, average order and the fee they give under the ACTIVE fee schedule, breakdown by city and by cuisine, month-by-month concentration, exposure if the largest partners leave. '
                .'Use it for "who brings the turnover", "how dependent are we on the big restaurants", "what kind of restaurants do we have". gmv is customers\' spend, NOT Foodsy revenue; the fee figures are the applied schedule, not collected amounts. '
                .'Never rank, sum or compute shares yourself. For fee scenarios use simulate_fees.',
            'schema' => [
                'type' => 'object',
                'properties' => [
                    'from' => ['type' => 'string', 'description' => 'First day, YYYY-MM-DD (optional, default: 12 months back).'],
                    'to' => ['type' => 'string', 'description' => 'Last day, YYYY-MM-DD (optional, default: today).'],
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
        $valid = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4));
        $to = $input['to'] ?? now()->toDateString();
        $from = $input['from'] ?? now()->subMonths(12)->toDateString();
        if (! $valid($to) || ! $valid($from) || $from > $to) {
            return ['Invalid period: use from and to as YYYY-MM-DD with from <= to.', true];
        }
        if (\Carbon\CarbonImmutable::parse($from)->diffInDays($to) > 1100) {
            return ['The period is longer than three years: ask for a shorter one.', true];
        }
        try {
            $result = Concentration::analyse(Period::make($from, $to));
            $result['data_nature'] = DataQuality::dataset()['synthetic']
                ? 'SYNTHETIC demo data: state it first; these are not real customers or a real market.'
                : 'Historical orders of this database.';
        } catch (\Throwable $e) {
            report($e);

            return ['The concentration analysis failed on the server. Say the analysis is incomplete and do not invent figures.', true];
        }

        return ['Concentration result (computed by the server; report these figures as they are): '.json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION), false];
    }
}
