<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * VATSSA: one change of a training's queue date, so an earlier date can be restored.
 */
class VatssaQueueDateChange extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $table = 'vatssa_queue_date_history';

    protected $fillable = ['training_id', 'old_date', 'new_date', 'reason', 'changed_by'];

    protected $casts = ['old_date' => 'datetime', 'new_date' => 'datetime'];

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
