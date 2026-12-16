<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * VATSSA: the theory stage's state of one training. Created on first use.
 */
class VatssaTrainingMeta extends Model
{
    use HasFactory;

    public const NOT_PASSED = 'not_passed';

    public const PASSED = 'passed';

    public const OVERRIDDEN = 'overridden';

    public const NOT_REQUIRED = 'not_required';

    public const DONE = [self::PASSED, self::OVERRIDDEN, self::NOT_REQUIRED];

    public const MANUAL = [self::OVERRIDDEN, self::NOT_REQUIRED];

    /** moodle_sync_state => [label, pill tone, icon]. */
    public const MOODLE_STATES = [
        'ok' => ['Enrolled', 'passed', 'fa-check'],
        'no_account' => ['No account yet', 'warn', 'fa-user-clock'],
        'failed' => ['Sync failing', 'danger', 'fa-triangle-exclamation'],
        'skipped' => ['Waived', 'muted', 'fa-ban'],
        'pending' => ['Not synced yet', 'muted', 'fa-clock'],
    ];

    /** theory_state => icon. */
    public const STATE_ICONS = ['passed' => 'fa-circle-check', 'overridden' => 'fa-forward', 'not_required' => 'fa-ban', 'not_passed' => 'fa-hourglass-half'];

    /** Reason on a Not passed row written by vatssa:theory-backfill: its enrolment sends no email. */
    public const BACKFILLED = 'Brought across before the Moodle link';

    /** The reason on a Pass by override given at go-live for a pass in the old, archived exam (4 Dec). */
    public const OLD_EXAM = 'Passed the old Moodle exam';

    protected $table = 'vatssa_training_meta';

    protected $primaryKey = 'training_id';

    public $incrementing = false;

    protected $guarded = [];

    protected $casts = [
        'theory_state_at' => 'datetime',
        'queue_date' => 'datetime',
        'mentor_lost_at' => 'datetime',
        'paused_until' => 'date',
        'moodle_sync_since' => 'datetime',
        'moodle_alerted' => 'boolean',
        'enrolled' => 'boolean',
        'attempts_reset' => 'boolean',
    ];

    protected $attributes = ['theory_state' => self::NOT_PASSED, 'moodle_sync_state' => 'pending'];

    /**
     * The row, created on first use. Only for code that writes. The row is kept on the
     * training object, so a later peek() in the same request sees what was written.
     */
    public static function for(Training $training): self
    {
        $cached = $training->getRelationValue('vatssaMeta');
        if ($cached instanceof self && $cached->exists) {
            return $cached;
        }

        try {
            $meta = self::find($training->id) ?? self::create(['training_id' => $training->id] + self::fromOldMark($training));
        } catch (UniqueConstraintViolationException) {
            // Two requests created it at once; the other won.
            $meta = self::findOrFail($training->id);
        }
        $training->setRelation('vatssaMeta', $meta);

        return $meta;
    }

    /**
     * The row if it exists, otherwise an unsaved one worked out from the training, for
     * reading. Views and gates use this, so looking at a training never creates a row
     * (which would make vatssa:theory-backfill skip it). A training without a row that
     * carries the old theory mark reads as Overridden.
     */
    public static function peek(Training $training): self
    {
        $loaded = $training->relationLoaded('vatssaMeta') ? $training->getRelation('vatssaMeta') : null;
        if ($loaded instanceof self) {
            return $loaded;
        }
        $meta = self::find($training->id) ?? self::fallback($training);
        $training->setRelation('vatssaMeta', $meta);

        return $meta;
    }

    /**
     * peek() for many trainings in one query, keyed by training id.
     *
     * @param  Collection<int, Training>  $trainings
     * @return Collection<int, self>
     */
    public static function peekMany(Collection $trainings): Collection
    {
        $missing = $trainings->reject(fn (Training $t) => $t->relationLoaded('vatssaMeta') && $t->getRelation('vatssaMeta') instanceof self);
        $rows = self::whereIn('training_id', $missing->pluck('id'))->get()->keyBy('training_id');
        foreach ($missing as $training) {
            $training->setRelation('vatssaMeta', $rows->get($training->id) ?? self::fallback($training));
        }

        return $trainings->mapWithKeys(fn (Training $t) => [$t->id => $t->getRelation('vatssaMeta')]);
    }

    /**
     * A first row for a training that carries the old theory mark keeps it, as the backfill does:
     * Overridden, with its place by its own dates, and never enrolled or emailed by the automation.
     *
     * @return array<string, mixed>
     */
    private static function fromOldMark(Training $training): array
    {
        $row = DB::table('trainings')->where('id', $training->id)->first(['theory_completed', 'started_at', 'created_at']);

        return ! $row?->theory_completed ? [] : [
            'theory_state' => self::OVERRIDDEN,
            'theory_state_reason' => 'Marked before the Moodle link',
            'theory_state_at' => now(),
            'override_scope' => 'training',
            'queue_date' => $row->started_at ?? $row->created_at,
            'enrolled' => true,
            'attempts_reset' => true,
            'moodle_sync_state' => 'skipped',
        ];
    }

    private static function fallback(Training $training): self
    {
        $meta = new self(['training_id' => $training->id]);
        $meta->theory_state = $training->theory_completed ? self::OVERRIDDEN : self::NOT_PASSED;
        $meta->moodle_sync_state = 'pending';

        return $meta;
    }

    public function training(): BelongsTo
    {
        return $this->belongsTo(Training::class);
    }

    public function stateBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'theory_state_by');
    }

    public function theoryDone(): bool
    {
        return in_array($this->theory_state, self::DONE, true);
    }

    /** @return array{0: string, 1: string, 2: string} label, tone, icon */
    public function moodleBadge(): array
    {
        // A waiver counts at once, not only after the next enrolment run.
        return self::MOODLE_STATES[$this->moodle_override_by ? 'skipped' : $this->moodle_sync_state] ?? ['Unknown', 'muted', 'fa-question'];
    }

    /** Overridden or Not required: set by hand, not by exam results. */
    public function isManual(): bool
    {
        return in_array($this->theory_state, self::MANUAL, true);
    }

    /**
     * Not enrolled yet, or enrolled before but the latest try (new ratings, a reopened training) did not work.
     */
    public function needsEnrolment(): bool
    {
        return ! $this->enrolled || in_array($this->moodle_sync_state, ['failed', 'no_account'], true);
    }

    public function isPaused(Training $training): bool
    {
        return $this->paused_until !== null || $training->paused_at !== null;
    }

    public function discordOverrideBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'discord_override_by');
    }

    public function moodleOverrideBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'moodle_override_by');
    }

    public static function label(string $state): string
    {
        return match ($state) {
            self::PASSED => 'Theory passed',
            self::OVERRIDDEN => 'Theory overridden',
            self::NOT_REQUIRED => 'No theory required',
            default => 'Theory not passed',
        };
    }
}
