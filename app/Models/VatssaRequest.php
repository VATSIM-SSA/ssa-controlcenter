<?php

namespace App\Models;

use App\Helpers\TrainingStatus;
use App\Services\VatssaPipelines;
use App\Services\VatssaTheory;
use App\Services\VatssaTrainingRules;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * VATSSA: a request from a training's mentor (or the student, for leave of absence or to close
 * their training) to the training staff. See VatssaRequestController.
 */
class VatssaRequest extends Model
{
    use HasFactory;

    protected $table = 'vatssa_requests';

    protected $guarded = ['id'];

    protected $casts = [
        'until' => 'date',
        'release_mentor' => 'boolean',
        'closed_at' => 'datetime',
    ];

    /** Type key => [label, icon, what completing it does]. */
    public const TYPES = [
        'solo' => ['Solo endorsement', 'fa-clock', 'Press Grant solo to create it. This request closes by itself once the solo is issued to the student.'],
        'exam_ready' => ['Ready for exam', 'fa-flag-checkered', 'Marking it done moves the training to Awaiting exam: the student is ready, and the exam is being scheduled. Book it with the student.'],
        'complete_ok' => ['Ready to complete', 'fa-circle-check', 'The mentor says the student is ready. Marking it done completes the training.'],
        'loa' => ['Leave of absence', 'fa-plane-departure', 'Pause training pauses it until the end date and emails the student and the mentor. Any solo endorsement the student holds ends.'],
        'close' => ['Close training', 'fa-xmark', 'Closes the training and emails the student the reason you write here.'],
        'other' => ['Task', 'fa-list-check', 'Do what it says, then mark it done.'],
        // Daniël, 3 Dec: two mentor requests. A no-show is a record; Student not responding sends the activity check.
        // Every exam report raises a task (Daniël, 4 Dec): a pass raises Ready to complete (and the Rating upgrade);
        // a failed, incomplete or postponed exam raises this one.
        'exam_result' => ['Exam result', 'fa-file-circle-check', 'Book the next step with the student, then mark it done.'],
        'no_show' => ['No-show', 'fa-user-xmark', 'The student missed a session. Done counts it as a no-show (the training may close at 3); decline it if it does not count.'],
        'not_responding' => ['Student not responding', 'fa-envelope-circle-check', 'Send activity check emails the student to confirm they want to continue. Not confirmed within 14 days, the training closes and the mentor is freed.'],
        'visiting_endorsement' => ['Visiting endorsement', 'fa-id-card', 'Membership checks the visitor\'s history, then the ATC Training Manager creates the visiting endorsement on the Endorsements page. Without it the visitor cannot control. Only staff who can grant visiting endorsements can mark this done, and only once the student has one in CC.'],
        'rating_upgrade' => ['Rating upgrade', 'fa-circle-arrow-up', 'Mark it done once the DD, DDD or Membership Manager has upgraded the rating at VATSIM.'],
    ];

    /** Raised by CC itself: Rating upgrade on a passed exam, Visiting endorsement on a completed Familiarisation. */
    public const SYSTEM_TYPES = ['rating_upgrade', 'visiting_endorsement', 'exam_result'];

    /** How an Exam result request's message starts, per result. */
    public const EXAM_FAILED = 'Failed the practical exam';

    /**
     * Special requests (Daniël, 3 Dec): rating upgrades, visiting endorsements and tasks (theory, extra
     * attempts, anything else). They need the ATC Training Manager or an admin, are green, and have their own
     * page. Solo, leave, close, ready for exam and ready to complete stay on the student's row in Open requests.
     */
    public const SPECIAL_TYPES = ['other', 'rating_upgrade', 'visiting_endorsement'];

    /** Special: a special type, or on a training Open requests does not list (the Theory stage, closed or completed). */
    public function isSpecial(): bool
    {
        return in_array($this->type, self::SPECIAL_TYPES, true)
            || ($this->training && (! $this->training->status->isOpen() || $this->training->status === TrainingStatus::IN_QUEUE));
    }

    /** Told to the student in Active training with a mentor: they cannot raise these two themselves. */
    public const MENTOR_ASKS = 'Your mentor must request your solo endorsement and tell us when you are ready for the exam. If you think you are ready, speak to them.';

    public const OPEN = 'open';

    public const DONE = 'done';

    public const DECLINED = 'declined';

    public function scopeOpen($query)
    {
        return $query->where('status', self::OPEN);
    }

    /** The open leave request on a training, if any. */
    public static function openLeave(Training $training): ?self
    {
        return self::open()->where('training_id', $training->id)->where('type', 'loa')->latest('id')->first();
    }

    /**
     * On leave, whether the mentor who asked wants to be released (true) or stay (false). Null leaves
     * it to staff: someone else asked, or that mentor is no longer on the training.
     */
    public function mentorChoice(): ?bool
    {
        return $this->release_mentor !== null && $this->training?->mentors->contains('id', $this->created_by)
            ? (bool) $this->release_mentor : null;
    }

    /**
     * The types this user may raise on this training (Daniël, 30 Nov). In the Theory stage, on the
     * waiting list and without a mentor (priority list): staff raise Task and Close training only.
     * With a mentor: leave (student, mentor, staff) and Task (mentor, staff), plus Ready for exam
     * (mentor, staff) in Active training, and Solo endorsement (mentor, staff) in Active training and
     * Awaiting exam, never for S1 (2 Dec). Refresh, Transfer, Familiarisation and FSS have no solo, Ready
     * for exam is Ready for checkout (optional), and only the mentor raises Ready to complete (2 Dec).
     * The student may ask to close from Active training on, with or without a mentor; before that
     * they close it themselves.
     *
     * @return array<int, string>
     */
    public static function raisableTypes(Training $training, User $user): array
    {
        if (! $training->status->isOpen()) {
            return [];
        }
        $mentor = $training->mentors->contains($user);
        $student = $user->is($training->user);
        $staff = $user->can('vatssaRequests', $training);
        $active = $training->status === TrainingStatus::ACTIVE_TRAINING;
        $notTraining = VatssaPipelines::notTraining($training);

        return array_values(array_filter(array_keys(self::TYPES), fn (string $type) => ! in_array($type, self::SYSTEM_TYPES, true) && match ($type) {
            'close' => ($staff && $notTraining) || ($student && VatssaPipelines::inTraining($training)),
            'loa' => ($mentor || $student || $staff) && ! $notTraining,
            'solo' => ($mentor || $staff) && VatssaTrainingRules::soloAllowed($training),
            'exam_ready' => ($mentor || $staff) && $active && ! $notTraining && ! VatssaTrainingMeta::peek($training)->isPaused($training),
            'complete_ok' => ($mentor || $staff) && ! $notTraining && VatssaTrainingRules::mentorFinishes($training), // staff too (4 Dec)
            'no_show' => ($mentor || $staff) && VatssaPipelines::inTraining($training) && $training->mentors->isNotEmpty(),
            'not_responding' => ($mentor || $staff) && VatssaPipelines::inTraining($training) && $training->mentors->isNotEmpty() && ! VatssaTrainingMeta::peek($training)->isPaused($training),
            default => $mentor || $staff,
        }));
    }

    /**
     * The types this user cannot raise again on this training because one is open (tasks, type
     * 'other', may be open several at once). For closing, the student is only held back by their
     * own request: they must not learn that staff asked to close their training.
     *
     * @return array<int, string>
     */
    public static function openTypes(Training $training, ?User $user): array
    {
        return self::open()->where('training_id', $training->id)->whereNotIn('type', ['other', 'no_show', 'exam_result'])->get(['type', 'created_by'])
            ->reject(fn (self $r) => $r->type === 'close' && $user?->is($training->user) && (int) $r->created_by !== (int) $user->id)
            ->pluck('type')->unique()->values()->all();
    }

    /**
     * Raise a request and write it to the training's timeline. Returns null when one of the
     * same type is already open (see openTypes; a rating upgrade is one per rating).
     *
     * @param  array<string, mixed>  $extra
     */
    public static function raise(Training $training, string $type, string $message, ?User $by, array $extra = []): ?self
    {
        $duplicate = $type === 'rating_upgrade'
            ? self::open()->where('training_id', $training->id)->where('type', $type)->where('rating_id', $extra['rating_id'] ?? null)->exists()
            : in_array($type, self::openTypes($training, $by), true);
        if ($duplicate) {
            return null;
        }
        $request = self::create(array_merge([
            'training_id' => $training->id, 'user_id' => $training->user_id, 'type' => $type,
            'message' => $message, 'created_by' => $by?->id ?? 0, // 0: raised by Control Center itself
        ], $extra));
        app(VatssaTheory::class)->log($training, 'Request raised: ' . $request->label()
            . ($request->until ? ' until ' . $request->until->toEuropeanDate() : '') . '. ' . $message, $by);

        return $request;
    }

    public function training(): BelongsTo
    {
        return $this->belongsTo(Training::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function rating(): BelongsTo
    {
        return $this->belongsTo(Rating::class);
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function label(): string
    {
        return self::labelFor($this->type, $this->training);
    }

    public static function labelFor(string $type, ?Training $training): string
    {
        return $type === 'exam_ready' && $training && VatssaTrainingRules::mentorFinishes($training)
            ? 'Ready for ' . (VatssaTrainingRules::isFss($training) ? 'the Operational Training Session' : 'checkout') : self::TYPES[$type][0] ?? $type;
    }

    /** What marking it done does, for the request's dialog. */
    public function doneText(): string
    {
        if ($this->type === 'exam_result') {
            return str_starts_with((string) $this->message, self::EXAM_FAILED)
                ? 'Marking it done moves the training back to Active training with the same mentor, for more sessions before the next attempt.'
                : 'Book a new exam date with the student, then mark it done. The training stays in Awaiting exam.';
        }
        if ($this->type === 'complete_ok' && $this->training && ! VatssaTrainingRules::mentorFinishes($this->training)) {
            return 'The practical exam is passed. Marking it done completes the training. The Rating upgrade request stays open until the rating is upgraded at VATSIM.';
        }
        return $this->type === 'exam_ready' && $this->training && VatssaTrainingRules::mentorFinishes($this->training)
            ? 'Marking it done moves the training to Awaiting exam. Arrange the ' . VatssaTrainingRules::checkoutName($this->training) . ' with the student.' : self::TYPES[$this->type][2];
    }

    /** Is the student told that the mentor asks for their solo and exam? */
    public static function showsMentorAsks(Training $training): bool
    {
        return $training->status === TrainingStatus::ACTIVE_TRAINING && $training->mentors->isNotEmpty()
            && ! VatssaTrainingRules::mentorFinishes($training);
    }

    public function icon(): string
    {
        return self::TYPES[$this->type][1] ?? 'fa-message';
    }
}
