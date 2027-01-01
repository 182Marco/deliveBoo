<?php

namespace App;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

// The single row with the active fee model and the admin's constraints.
#[Fillable(['model', 'commission_rate', 'max_effective_rate', 'min_margin_per_order'])]
class PlatformFeeSetting extends Model
{
    public const LEGACY = 'legacy';
    public const FIXED = 'fixed';
    public const PROGRESSIVE = 'progressive';
    public const COMBINED = 'combined';
    public const MODELS = [self::LEGACY, self::FIXED, self::PROGRESSIVE, self::COMBINED];

    protected function casts(): array
    {
        return [
            'commission_rate' => 'float',
            'max_effective_rate' => 'float',
            'min_margin_per_order' => 'float',
        ];
    }
}
