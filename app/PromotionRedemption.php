<?php

namespace App;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// One promotion applied to one order (§3), the source of the statistics. Nothing is fillable: only the order flow
// (pending with the order, paid after the charge, deleted when the payment fails) and the demo-data system write it.
class PromotionRedemption extends Model
{
    public const PENDING = 'pending';
    public const PAID = 'paid';

    protected function casts(): array
    {
        return [
            'discount' => 'float',
            'eligible_subtotal' => 'float',
            'first_order' => 'boolean',
            'served_at' => 'datetime',
        ];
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

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
