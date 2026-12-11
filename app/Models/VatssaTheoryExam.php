<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * VATSSA: the Moodle exam of one rating or endorsement. Edited on the Theory exams admin page.
 */
class VatssaTheoryExam extends Model
{
    use HasFactory;

    protected $table = 'vatssa_theory_exams';

    protected $fillable = ['rating_id', 'moodle_course_id', 'moodle_quiz_id', 'moodle_cmid', 'override_group_id', 'lower_course_ids', 'active'];

    protected $casts = ['lower_course_ids' => 'array', 'active' => 'boolean'];

    public function rating(): BelongsTo
    {
        return $this->belongsTo(Rating::class);
    }

    /**
     * Every Moodle course a student of this rating is enrolled in: its own and the ones below it.
     *
     * @return array<int>
     */
    public function courseIds(): array
    {
        return array_values(array_unique(array_map('intval', [$this->moodle_course_id, ...($this->lower_course_ids ?? [])])));
    }
}
