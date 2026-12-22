<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * VATSSA: one attempt at an old, archived Moodle exam (Daniël, 4 Dec). A record only: it never
 * counts as passing the theory. The backfill uses it once, for trainings open at go-live.
 */
class VatssaArchivedExamResult extends Model
{
    use HasFactory;

    protected $table = 'vatssa_archived_exam_results';

    /** The pass mark of every old exam: 80% of its maximum (16/20). */
    public const PASS_SHARE = 0.8;

    protected $fillable = ['user_id', 'rating_id', 'exam', 'grade', 'max_grade', 'score_percent', 'passed', 'finished_at', 'seq'];

    protected $casts = ['passed' => 'boolean', 'finished_at' => 'datetime', 'grade' => 'float', 'max_grade' => 'float', 'score_percent' => 'float'];

    public function rating(): BelongsTo
    {
        return $this->belongsTo(Rating::class);
    }
}
