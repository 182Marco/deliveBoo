<?php

namespace App;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// What a promotion applies to (§3): exactly one of plate_id and course (one of Plate::COURSES); excluded = removed
// from the promotion. A dish of another restaurant is refused when written and ignored when read.
#[Fillable(['plate_id', 'course', 'excluded'])]
#[WithoutTimestamps]
class PromotionTarget extends Model
{
    protected function casts(): array
    {
        return ['excluded' => 'boolean'];
    }

    public function promotion(): BelongsTo
    {
        return $this->belongsTo(Promotion::class);
    }

    public function plate(): BelongsTo
    {
        return $this->belongsTo(Plate::class)->withTrashed();
    }
}
