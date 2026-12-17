<?php

namespace App\Promotions;

use App\Promotion;

/**
 * The ready-made offers of the "New promotion" page (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §6.3): one click
 * on a preset opens the form with every field filled, so the commonest promotions are three interactions long.
 * The values are form values (see Admin\PromotionController::formValues), the labels are partner.promotions.form.preset.*.
 */
final class Presets
{
    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return [
            'all20' => ['kind' => Promotion::PERCENT, 'value' => 20],
            'happy' => ['kind' => Promotion::PERCENT, 'value' => 20, 'time_from' => '18:00', 'time_to' => '20:00'],
            'welcome' => ['kind' => Promotion::AMOUNT_OFF, 'value' => 5, 'audience' => 'new', 'min_subtotal' => 20],
            'winback' => ['kind' => Promotion::PERCENT, 'value' => 15, 'audience' => 'lapsed'],
            'loyal' => ['kind' => Promotion::PERCENT, 'value' => 10, 'audience' => 'frequent'],
            'special' => ['kind' => Promotion::SPECIAL_PRICE, 'value' => 9, 'target' => 'plates'],
            'lunch' => ['kind' => Promotion::PERCENT, 'value' => 15, 'weekdays' => [0, 1, 2, 3, 4], 'time_from' => '11:00', 'time_to' => '15:00'],
        ];
    }

    public static function find(?string $key): ?array
    {
        return $key !== null ? (self::all()[$key] ?? null) : null;
    }
}
