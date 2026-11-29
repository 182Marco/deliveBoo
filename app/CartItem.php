<?php

namespace App;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// One line of a cart: a plate, its options (ids only, see App\Plates\PlateOptions) and its number
// of portions. Unique per cart, plate and options_key: the same plate customised differently is another line.
#[Fillable(['plate_id', 'quantity', 'options', 'options_key'])]
class CartItem extends Model
{
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'options' => 'array',
        ];
    }

    public function cart(): BelongsTo
    {
        return $this->belongsTo(Cart::class);
    }

    // withTrashed: a plate deleted by the restaurant stays visible in the cart as "no longer available"
    public function plate(): BelongsTo
    {
        return $this->belongsTo(Plate::class)->withTrashed();
    }
}
