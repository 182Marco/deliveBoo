<?php

namespace App;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

// One bracket of the platform fee: fixed (EUR per order, by order amount) or progressive (share of the
// restaurant's monthly turnover). Written only through App\Platform\FeeSchedule's controller, never by seeders after the first run.
#[Fillable(['kind', 'from_amount', 'to_amount', 'value', 'sort'])]
class PlatformFeeTier extends Model
{
    public const FIXED = 'fixed';
    public const PROGRESSIVE = 'progressive';

    protected function casts(): array
    {
        return [
            'from_amount' => 'float',
            'to_amount' => 'float',
            'value' => 'float',
            'sort' => 'integer',
        ];
    }
}
