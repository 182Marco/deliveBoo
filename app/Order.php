<?php

namespace App;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['price', 'customer_name', 'customer_lastName', 'customer_email', 'customer_phone', 'customer_address', 'restaurant_id'])]
// status, payment_driver, transaction_id, payment_error, user_id and scheduled_for are not fillable on purpose:
// only the payment flow (Api\OrderController) writes them (user_id from the session, never from the client;
// scheduled_for checked against the opening hours, App\Restaurants\OpeningSchedule; subtotal and discount from the
// promotion engine, price = amount charged)
class Order extends Model
{
    public const PENDING = 'pending';
    public const PAID = 'paid';
    public const FAILED = 'failed';

    // delivery progress of a paid order (fulfillment_status)
    public const RECEIVED = 'received';
    public const PREPARING = 'preparing';
    public const OUT_FOR_DELIVERY = 'out_for_delivery';
    public const DELIVERED = 'delivered';
    public const CANCELLED = 'cancelled';

    protected function casts(): array
    {
        return [
            // DECIMAL on MySQL is read as a string
            'price' => 'float',
            // null = order written before the promotions (subtotal = price)
            'subtotal' => 'float',
            'discount' => 'float',
            'delivered_at' => 'datetime',
            // null = leaves as soon as it is paid (.claude/plans/PIANO_PARTENZA_ORDINI.md)
            'scheduled_for' => 'datetime',
        ];
    }

    // only the orders actually paid count for the restaurateur (list and stats)
    public function scopePaid(Builder $query): Builder
    {
        return $query->where('status', self::PAID);
    }

    // who processed the payment, as shown to the restaurateur: seeded demo orders have no driver
    public function paymentProvider(): string
    {
        return match ($this->payment_driver) {
            'braintree' => __(config('services.braintree.environment') === 'production' ? 'partner.orders.provider.braintree' : 'partner.orders.provider.sandbox'),
            'fake' => __('partner.orders.provider.fake'),
            default => __('partner.orders.provider.demo'),
        };
    }

    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class);
    }

    // the customer account that placed the order; null for guest checkout
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    // the customer's review of this order (one at most)
    public function review(): HasOne
    {
        return $this->hasOne(Review::class);
    }

    public function plates(): BelongsToMany
    {
        // quantity and unit price paid: the history does not follow later price changes.
        // withTrashed: a plate deleted by the restaurateur stays in its past orders
        // discount and promotion_id: discount of the line and the promotion that gave it (unit_price = list price)
        return $this->belongsToMany(Plate::class)->withPivot('quantity', 'unit_price', 'options', 'options_key', 'discount', 'promotion_id')->withTrashed();
    }

    // promotions applied to this order (pending until the charge)
    public function redemptions(): HasMany
    {
        return $this->hasMany(PromotionRedemption::class);
    }
}
