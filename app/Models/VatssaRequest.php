<?php

namespace App\Models;

use App\Helpers\TrainingStatus;
use App\Services\VatssaPipelines;
use App\Services\VatssaTheory;
use App\Services\VatssaTrainingRules;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * VATSSA: a request from a training's mentor (or the student, for leave of absence or to close
 * their training) to the training staff. See VatssaRequestController.
 */
class VatssaRequest extends Model
{
    protected $table = 'vatssa_requests';

    protected $guarded = ['id'];

    protected $casts = [
        'until' => 'date',
        'release_mentor' => 'boolean',
        'closed_at' => 'datetime',
    ];

    /** Type key => [label, icon, what completing it does]. */
    public const TYPES = [
        'solo' => ['Solo endorsement', 'fa-clock', 'Grant the solo endorsement on the Endorsements page, then mark this done.'],
        'exam_ready' => ['Ready for exam', 'fa-flag-checkered', 'Marking it done moves the training to Awaiting exam. Book the exam with the student.'],
        'loa' => ['Leave of absence', 'fa-plane-departure', 'Pause training pauses it until the end date and emails the student and the mentor.'],
        'close' => ['Close training', 'fa-xmark', 'Closes the training and emails the student the reason you write here.'],
        'other' => ['Task', 'fa-list-check', 'Do what it says, then mark it done.'],
        'visiting_endorsement' => ['Visiting endorsement', 'fa-id-card', 'Create the visiting endorsement on the Endorsements page, then mark this done.'],
        'rating_upgrade' => ['Rating upgrade', 'fa-circle-arrow-up', 'Marking it done asks for the upgrade the way upstream did (Division API, if on). Make sure the rating is upgraded at VATSIM.'],
    ];

    /** Raised by CC itself: Rating upgrade on a passed exam, Visiting endorsement on a completed Familiarisation. */
    public const SYSTEM_TYPES = ['rating_upgrade', 'visiting_endorsement'];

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
     * With a mentor: leave (student, mentor, staff) and Task (mentor, staff), plus Solo endorsement
     * and Ready for exam (mentor, staff) in Active training only. Refresh, Transfer and
     * Familiarisation have no solo, and Ready for exam is Ready for checkout (optional). The student may ask to close from
     * Active training on, with or without a mentor; before that they close it themselves.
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
            'solo' => ($mentor || $staff) && $active && ! $notTraining && ! VatssaTrainingRules::mentorFinishes($training),
            'exam_ready' => ($mentor || $staff) && $active && ! $notTraining,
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
        return self::open()->where('training_id', $training->id)->where('type', '!=', 'other')->get(['type', 'created_by'])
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
            ? 'Ready for checkout' : self::TYPES[$type][0] ?? $type;
    }

    /** What marking it done does, for the request's dialog. */
    public function doneText(): string
    {
        return $this->type === 'exam_ready' && $this->training && VatssaTrainingRules::mentorFinishes($this->training)
            ? 'Marking it done moves the training to Awaiting exam. Arrange the checkout with the student.' : self::TYPES[$this->type][2];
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
