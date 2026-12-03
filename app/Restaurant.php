<?php

namespace App;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

#[Fillable(['name', 'description', 'price_range', 'phone', 'city', 'address', 'img'])]
class Restaurant extends Model
{
    // opening hours are local times of the service area (canton of Zurich), the app runs in UTC
    public const TIMEZONE = 'Europe/Zurich';

    // restaurants are opened by slug (site and admin): on collision append a counter
    public static function uniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name, '-') ?: 'restaurant';
        $slug = $base;
        $i = 2;
        while (static::where('slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            $slug = $base . '-' . $i++;
        }

        return $slug;
    }

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'delivery_fee' => 'float',
            'min_order' => 'float',
            'accepting_orders' => 'boolean',
            // aggregates of the reviews, written only by App\Reviews\RestaurantRating
            'rating_avg' => 'float',
            'rating_count' => 'integer',
            'rating_score' => 'float',
        ];
    }

    // "Guest favourites": Bayesian score first (a few 5-star reviews do not beat hundreds of good ones)
    public function scopeTopRated(Builder $query): Builder
    {
        return $query->whereNotNull('rating_score')
            ->orderByDesc('rating_score')->orderByDesc('rating_count')->orderBy('id');
    }

    // open at a moment: a service of that weekday (0 = Monday) already started and not closed yet,
    // or the part after midnight of a service of the day before (closes_at <= opens_at)
    public function scopeOpenAt(Builder $query, CarbonInterface $at): Builder
    {
        $local = $at->copy()->setTimezone(self::TIMEZONE);
        $day = $local->dayOfWeekIso - 1;
        $time = $local->format('H:i:s');

        return $query->whereHas('openingHours', fn (Builder $hours) => $hours->where(fn (Builder $any) => $any
            ->where(fn (Builder $today) => $today->where('weekday', $day)->where('opens_at', '<=', $time)
                ->where(fn (Builder $end) => $end->where('closes_at', '>', $time)->orWhereColumn('closes_at', '<=', 'opens_at')))
            ->orWhere(fn (Builder $tail) => $tail->where('weekday', ($day + 6) % 7)
                ->whereColumn('closes_at', '<=', 'opens_at')->where('closes_at', '>', $time))));
    }

    public function openingHours(): HasMany
    {
        return $this->hasMany(OpeningHour::class)->orderBy('weekday')->orderBy('opens_at');
    }

    // promotions of this place (soft-deleted ones stay in the history of the orders)
    public function promotions(): HasMany
    {
        return $this->hasMany(Promotion::class);
    }

    public function plates(): HasMany
    {
        return $this->hasMany(Plate::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function types(): BelongsToMany
    {
        return $this->belongsToMany(Type::class);
    }
}
