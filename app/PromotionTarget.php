<?php

namespace App;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// A dish or a course a promotion acts on, or leaves out (excluded). Exactly one of plate_id and course;
// target_key (not fillable) is derived from them on save.
#[Fillable(['promotion_id', 'plate_id', 'course', 'excluded'])]
class PromotionTarget extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['excluded' => 'boolean'];
    }

    protected static function booted(): void
    {
        // the unique key of the target (see the migration)
        static::saving(function (self $target) {
            $target->target_key = $target->plate_id ? 'p:'.$target->plate_id : 'c:'.$target->course;
        });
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
