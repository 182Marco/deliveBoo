<?php

namespace App;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// One order that used a promotion: the source of the campaign statistics. It is pending with the order and paid
// after the charge. Written only by the order flow (and by App\Demo for the demo campaigns), hence nothing is
// fillable by a request.
#[Fillable([
    'promotion_id', 'order_id', 'restaurant_id', 'user_id', 'customer_email', 'discount', 'eligible_subtotal',
    'first_order', 'served_at', 'status',
])]
class PromotionRedemption extends Model
{
    public const PENDING = 'pending';
    public const PAID = 'paid';

    protected function casts(): array
    {
        return [
            // DECIMAL on MySQL is read as a string
            'discount' => 'float',
            'eligible_subtotal' => 'float',
            'first_order' => 'boolean',
            'served_at' => 'datetime',
        ];
    }

    public function scopePaid(Builder $query): Builder
    {
        return $query->where('status', self::PAID);
    }

    public function promotion(): BelongsTo
    {
        return $this->belongsTo(Promotion::class)->withTrashed();
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class);
    }
}
