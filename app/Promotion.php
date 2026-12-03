<?php

namespace App;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

// A promotion of a restaurant (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §2–§3). status, the counters,
// activated_at and demo_key are not fillable: the partner actions set the status, the order flow writes the counters
// under lock, the demo-data system the demo_key. The time state (scheduled, live, expired, exhausted) is derived.
#[Fillable([
    'name', 'kind', 'scope', 'value', 'audience', 'audience_params', 'min_subtotal', 'min_items', 'stackable',
    'starts_at', 'ends_at', 'weekdays', 'time_from', 'time_to', 'max_redemptions', 'max_per_customer', 'budget',
])]
class Promotion extends Model
{
    use SoftDeletes;

    // kind
    public const PERCENT = 'percent';
    public const AMOUNT_OFF = 'amount_off';
    public const SPECIAL_PRICE = 'special_price';
    public const KINDS = [self::PERCENT, self::AMOUNT_OFF, self::SPECIAL_PRICE];

    // scope
    public const ITEMS = 'items';
    public const ORDER = 'order';
    public const SCOPES = [self::ITEMS, self::ORDER];

    // audience: everybody, or a segment of the logged-in customers (App\Promotions\Audience, config/promotions.php)
    public const ALL = 'all';
    public const AUDIENCES = [self::ALL, 'new', 'regular', 'frequent', 'occasional', 'lapsed', 'top_spenders', 'low_spenders'];

    // saved status
    public const DRAFT = 'draft';
    public const ACTIVE = 'active';
    public const PAUSED = 'paused';
    public const STATUSES = [self::DRAFT, self::ACTIVE, self::PAUSED];

    // weekdays mask: bit 0 = Monday … bit 6 = Sunday
    public const EVERY_DAY = 127;

    protected function casts(): array
    {
        return [
            // DECIMAL on MySQL is read as a string
            'value' => 'float',
            'min_subtotal' => 'float',
            'budget' => 'float',
            'discount_total' => 'float',
            'audience_params' => 'array',
            'stackable' => 'boolean',
            'min_items' => 'integer',
            'weekdays' => 'integer',
            'max_redemptions' => 'integer',
            'max_per_customer' => 'integer',
            'redemptions_count' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'activated_at' => 'datetime',
        ];
    }

    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class);
    }

    public function targets(): HasMany
    {
        return $this->hasMany(PromotionTarget::class);
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(PromotionRedemption::class);
    }

    // rules frozen after the first redemption (§2.4): only name, end, limits and status may change
    public function isLocked(): bool
    {
        return $this->redemptions()->exists();
    }
}
