<?php

namespace App\Platform;

use App\PlatformFeeSetting;
use App\PlatformFeeTier;

/** What the Maps tab shows of the fee configuration: the stored brackets, the model, the constraints and the warnings. */
final class FeeView
{
    public static function data(?float $averageOrder = null): array
    {
        $schedule = FeeSchedule::load();
        $tiers = PlatformFeeTier::query()->orderBy('kind')->orderBy('from_amount')->get();
        $setting = PlatformFeeSetting::query()->first();
        $warnings = [];
        if ($schedule->isFallback()) {
            $warnings[] = 'fallback';
        }
        if (FeeSchedule::incompatible($schedule->maxEffectiveRate, $schedule->minMarginPerOrder, (float) $averageOrder, (float) config('platform.simulated_delivery_cost'))) {
            $warnings[] = 'incompatible';
        }

        return [
            'model' => $setting?->model ?? PlatformFeeSetting::LEGACY,
            'models' => PlatformFeeSetting::MODELS,
            'fixed' => $tiers->where('kind', PlatformFeeTier::FIXED)->values(),
            'progressive' => $tiers->where('kind', PlatformFeeTier::PROGRESSIVE)->values(),
            'cap' => $schedule->maxEffectiveRate,
            'margin' => $schedule->minMarginPerOrder,
            'warnings' => $warnings,
            'legacyRate' => $schedule->legacyRate(),
            'average' => $averageOrder,
        ];
    }
}
