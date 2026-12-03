<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * VATSSA: one exam attempt from Moodle, or a permanent override. A pass belongs to
 * the rating, not to one quiz, so a replaced quiz keeps old passes.
 */
class VatssaTheoryResult extends Model
{
    use HasFactory;

    protected $table = 'vatssa_theory_results';

    protected $fillable = ['user_id', 'rating_id', 'moodle_quiz_id', 'moodle_attempt_id', 'attempt_number', 'score_percent',
        'passed', 'finished_at', 'source', 'override_by', 'override_reason'];

    protected $casts = ['passed' => 'boolean', 'finished_at' => 'datetime', 'score_percent' => 'float'];

    public function rating(): BelongsTo
    {
        return $this->belongsTo(Rating::class);
    }

    public function overrideBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'override_by');
    }
}
