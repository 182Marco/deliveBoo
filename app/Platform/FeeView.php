<?php

namespace App\Platform;

use App\PlatformFeeSetting;
use App\PlatformFeeTier;

/**
 * What the Maps tab and the restaurateur's read-only panel show of the fee configuration: the stored brackets, the model,
 * the constraints, which brackets the active model really uses, the formula in words and the warnings (never blocking).
 */
final class FeeView
{
    public static function data(?float $averageOrder = null): array
    {
        $schedule = FeeSchedule::load();
        $tiers = PlatformFeeTier::query()->orderBy('kind')->orderBy('from_amount')->get();
        $setting = PlatformFeeSetting::query()->first();
        $fixed = $tiers->where('kind', PlatformFeeTier::FIXED)->values();
        $progressive = $tiers->where('kind', PlatformFeeTier::PROGRESSIVE)->values();
        $model = $setting?->model ?? PlatformFeeSetting::LEGACY;
        $applied = $schedule->effectiveModel();
        $cap = $schedule->maxEffectiveRate;

        $warnings = [];
        if ($schedule->isFallback()) {
            $warnings[] = __('platform.fees.warnings.fallback', ['rate' => number_format($schedule->legacyRate() * 100, 0).'%']);
        }
        if ($applied === PlatformFeeSetting::LEGACY && $cap !== null) {
            $warnings[] = __('platform.fees.capInactive');
        }
        if ($averageOrder !== null && ($incompatible = FeeConfigValidator::incompatibility($cap, $schedule->minMarginPerOrder, $averageOrder, (float) config('platform.simulated_delivery_cost')))) {
            $warnings[] = $incompatible['message'];
        }
        foreach ([[PlatformFeeTier::FIXED, $fixed], [PlatformFeeTier::PROGRESSIVE, $progressive]] as [$kind, $rows]) {
            $brackets = $rows->map(fn ($t) => ['from' => (float) $t->from_amount, 'to' => $t->to_amount === null ? null : (float) $t->to_amount, 'value' => (float) $t->value])->all();
            foreach (FeeConfigValidator::warnings($kind, $brackets, $cap) as $w) {
                $warnings[] = $w['message'];
            }
        }

        return [
            'model' => $model,
            'models' => PlatformFeeSetting::MODELS,
            'fixed' => $fixed,
            'progressive' => $progressive,
            'cap' => $cap,
            'margin' => $schedule->minMarginPerOrder,
            'warnings' => $warnings,
            'legacyRate' => $schedule->legacyRate(),
            'average' => $averageOrder,
            // the model really applied (a fallback applies the flat commission) and the kinds it uses
            'applied' => $applied,
            'inUse' => [
                PlatformFeeTier::FIXED => in_array($applied, [PlatformFeeSetting::FIXED, PlatformFeeSetting::COMBINED], true),
                PlatformFeeTier::PROGRESSIVE => in_array($applied, [PlatformFeeSetting::PROGRESSIVE, PlatformFeeSetting::COMBINED], true),
            ],
            'capApplies' => $applied !== PlatformFeeSetting::LEGACY && $cap !== null,
        ];
    }
}
