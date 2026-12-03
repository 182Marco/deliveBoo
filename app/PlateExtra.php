<?php

namespace App;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// An extra offered on a plate (.claude/plans/PIANO_PERSONALIZZAZIONE.md): an ingredient of the registry with
// its surcharge per portion and the most portions (1..3) one line of the bag can take.
#[Fillable(['plate_id', 'ingredient_id', 'price', 'max_quantity', 'position'])]
class PlateExtra extends Model
{
    public const MAX_QUANTITY = 3;

    protected function casts(): array
    {
        return [
            // DECIMAL on MySQL is read as a string: prices are summed
            'price' => 'float',
            'max_quantity' => 'integer',
            'position' => 'integer',
        ];
    }

    public function plate(): BelongsTo
    {
        return $this->belongsTo(Plate::class)->withTrashed();
    }

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }
}
