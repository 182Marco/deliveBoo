<?php

namespace App;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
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

    // derived time states (never stored): the saved status plus dates, counters and budget
    public const SCHEDULED = 'scheduled';
    public const LIVE = 'live';
    public const EXPIRED = 'expired';
    public const EXHAUSTED = 'exhausted';

    /** draft, paused, or for an active promotion: scheduled, live, expired or exhausted at $now */
    public function state(CarbonInterface $now): string
    {
        if ($this->status !== self::ACTIVE) {
            return $this->status;
        }
        if ($this->ends_at !== null && $this->ends_at <= $now) {
            return self::EXPIRED;
        }
        if ($this->isExhausted()) {
            return self::EXHAUSTED;
        }

        return $this->starts_at !== null && $this->starts_at > $now ? self::SCHEDULED : self::LIVE;
    }

    /** total redemptions reached, or no budget left */
    public function isExhausted(): bool
    {
        return ($this->max_redemptions !== null && $this->redemptions_count >= $this->max_redemptions)
            || ($this->budget !== null && $this->discount_total >= $this->budget);
    }

    /**
     * active promotions whose dates contain $moment and with redemptions and budget left; the days and hours of the
     * week are checked in PHP by PromotionSchedule (the same rule everywhere)
     */
    public function scopeLiveAt(Builder $query, CarbonInterface $moment): Builder
    {
        $at = $moment->copy()->utc()->toDateTimeString();

        return $query->where('status', self::ACTIVE)
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $at))
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $at))
            ->where(fn (Builder $q) => $q->whereNull('max_redemptions')->orWhereColumn('redemptions_count', '<', 'max_redemptions'))
            ->where(fn (Builder $q) => $q->whereNull('budget')->orWhereColumn('discount_total', '<', 'budget'));
    }

    /** active promotions of a restaurant that are live or scheduled at $now: they count towards max_live_per_restaurant */
    public static function liveCount(int $restaurantId, ?int $except = null, ?CarbonInterface $now = null): int
    {
        $now ??= now();

        return self::where('restaurant_id', $restaurantId)->where('status', self::ACTIVE)
            ->when($except !== null, fn (Builder $q) => $q->whereKeyNot($except))->get()
            ->filter(fn (Promotion $p) => in_array($p->state($now), [self::LIVE, self::SCHEDULED], true))
            ->count();
    }

    // rules frozen after the first redemption (§2.4): only name, end, limits and status may change
    public function isLocked(): bool
    {
        return $this->redemptions()->exists();
    }
}
