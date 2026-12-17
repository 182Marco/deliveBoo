<?php

namespace App;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

// A promotion of a restaurant (.claude/plans/PROMOTIONS_IMPLEMENTATION_PLAN.md §2-§3). The rules are typed columns.
// status, activated_at, redemptions_count, discount_total, restaurant_id and demo_key are not fillable on purpose:
// the controllers and the order flow (under lock) write them. The temporal state is derived, never stored.
#[Fillable([
    'name', 'kind', 'scope', 'value', 'audience', 'audience_params', 'min_subtotal', 'min_items', 'stackable',
    'starts_at', 'ends_at', 'weekdays', 'time_from', 'time_to', 'max_redemptions', 'max_per_customer', 'budget',
])]
class Promotion extends Model
{
    use SoftDeletes;

    public const PERCENT = 'percent';
    public const AMOUNT_OFF = 'amount_off';
    public const SPECIAL_PRICE = 'special_price';
    public const KINDS = [self::PERCENT, self::AMOUNT_OFF, self::SPECIAL_PRICE];

    public const SCOPE_ITEMS = 'items';
    public const SCOPE_ORDER = 'order';
    public const SCOPES = [self::SCOPE_ITEMS, self::SCOPE_ORDER];

    public const ALL = 'all';
    public const AUDIENCES = ['all', 'new', 'regular', 'frequent', 'occasional', 'lapsed', 'top_spenders', 'low_spenders'];

    // saved status; scheduled / live / expired / exhausted are derived
    public const DRAFT = 'draft';
    public const ACTIVE = 'active';
    public const PAUSED = 'paused';
    public const STATUSES = [self::DRAFT, self::ACTIVE, self::PAUSED];

    // every day of the week in the weekdays mask (bit 0 = Monday)
    public const EVERY_DAY = 127;

    protected function casts(): array
    {
        return [
            // DECIMAL on MySQL is read as a string: the discounts are summed
            'value' => 'float',
            'min_subtotal' => 'float',
            'budget' => 'float',
            'discount_total' => 'float',
            'min_items' => 'integer',
            'weekdays' => 'integer',
            'max_redemptions' => 'integer',
            'max_per_customer' => 'integer',
            'redemptions_count' => 'integer',
            'stackable' => 'boolean',
            'audience_params' => 'array',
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

    // the promotions a restaurateur has switched on (the dates and the limits are checked by the engine)
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::ACTIVE);
    }

    // switched on, started, not ended and with room left in its limits and budget. The weekdays and the time slot are
    // checked on the departure time by PromotionSchedule (the engine), they cannot be a simple query
    public function scopeLiveAt(Builder $query, \Carbon\CarbonInterface $moment): Builder
    {
        return $query->where('status', self::ACTIVE)
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $moment))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $moment))
            ->where(fn ($q) => $q->whereNull('max_redemptions')->orWhereColumn('redemptions_count', '<', 'max_redemptions'))
            ->where(fn ($q) => $q->whereNull('budget')->orWhereColumn('discount_total', '<', 'budget'));
    }

    // what the restaurateur sees: draft / paused as saved, otherwise scheduled / expired / exhausted / live from the dates
    // and the counters (never stored)
    public function state(\Carbon\CarbonInterface $now): string
    {
        if ($this->status !== self::ACTIVE) {
            return $this->status;
        }
        if ($this->starts_at && $now < $this->starts_at) {
            return 'scheduled';
        }
        if ($this->ends_at && $now >= $this->ends_at) {
            return 'expired';
        }
        if (($this->max_redemptions !== null && $this->redemptions_count >= $this->max_redemptions)
            || ($this->budget !== null && $this->discount_total >= $this->budget)) {
            return 'exhausted';
        }

        return 'live';
    }

    // a promotion that has redemptions keeps its rules (§2.4): only the name, the end, the limits and the status change
    public function isFrozen(): bool
    {
        return $this->redemptions_count > 0 || $this->redemptions()->exists();
    }
}
