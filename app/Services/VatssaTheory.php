<?php

namespace App\Services;

use App\Helpers\InterestStatus;
use App\Helpers\TrainingStatus;
use App\Http\Controllers\TrainingActivityController;
use App\Models\Training;
use App\Models\TrainingInterest;
use App\Models\User;
use App\Models\VatssaQueueDateChange;
use App\Models\VatssaTheoryExam;
use App\Models\VatssaTheoryResult;
use App\Models\VatssaTrainingMeta;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * VATSSA: the theory state of a training, and everything that changes it.
 *
 * Not passed and Passed are set here only, from exam results. Overridden and Not
 * required are set by hand (training.override) and stay until removed by hand or
 * until the ratings change. `trainings.theory_completed` is kept as a cache of
 * "theory done", so upstream-facing badges keep working.
 */
class VatssaTheory
{
    public const ACTIVITY = 'VATSSA_THEORY';

    /**
     * The exams the training's ratings need.
     *
     * @return Collection<int, VatssaTheoryExam>
     */
    public function examsFor(Training $training): Collection
    {
        $ratingIds = $training->ratings()->pluck('ratings.id');

        return VatssaTheoryExam::whereIn('rating_id', $ratingIds)->where('active', true)->with('rating')->get();
    }

    public function hasPassed(int $cid, int $ratingId): bool
    {
        return VatssaTheoryResult::where('user_id', $cid)->where('rating_id', $ratingId)->where('passed', true)->exists();
    }

    /**
     * In the theory stage: open, In queue or Pre-training, theory not done.
     */
    public function inTheoryStage(Training $training): bool
    {
        return VatssaPipelines::isWaiting($training)
            && ! VatssaTrainingMeta::peek($training)->theoryDone();
    }

    /**
     * Work the system state out again from the results. Manual states are left alone.
     *
     * Returns true when the training has just become Passed.
     */
    public function refresh(Training $training, bool $notify = true): bool
    {
        // Settled once the training has a mentor: a later regrade or deleted attempt changes nothing.
        if (! $this->theoryOpen($training)) {
            return false;
        }

        $meta = VatssaTrainingMeta::for($training);
        if (in_array($meta->theory_state, [VatssaTrainingMeta::OVERRIDDEN, VatssaTrainingMeta::NOT_REQUIRED], true)) {
            return false;
        }

        $exams = $this->examsFor($training);
        // No exam on any rating: waits in Theory until someone sets Not required (Daniël, 25 Nov).
        if ($exams->isEmpty()) {
            return false;
        }

        $passed = $exams->every(fn (VatssaTheoryExam $exam) => $this->hasPassed($training->user_id, $exam->rating_id));
        $new = $passed ? VatssaTrainingMeta::PASSED : VatssaTrainingMeta::NOT_PASSED;

        if ($new === $meta->theory_state) {
            return false;
        }

        // Claimed in one write: a push and the sync with the same pass must not both log and email it.
        $claimed = DB::transaction(function () use ($training, $meta, $new) {
            if (! VatssaTrainingMeta::whereKey($training->id)->where('theory_state', $meta->theory_state)->update(['theory_state' => $new])) {
                return false;
            }
            $this->setState($training, $meta, $new, null, null, null);

            return true;
        });
        if (! $claimed) {
            $meta->refresh();

            return false;
        }

        if ($new === VatssaTrainingMeta::PASSED) {
            $names = $exams->map(fn ($e) => $e->rating->name)->implode(', ');
            $this->log($training, 'Theory passed: ' . $names . '.');
            if ($notify) {
                app(VatssaTrainingMail::class)->send($training, 'theory_passed');
            }

            return true;
        }

        $this->log($training, 'Theory not passed.');

        return false;
    }

    /**
     * Overridden or Not required, by hand. A permanent override records a pass of each
     * exam on the training, so it counts for every later training.
     */
    public function setManual(Training $training, string $state, string $scope, string $reason, User $actor): void
    {
        abort_unless(in_array($state, [VatssaTrainingMeta::OVERRIDDEN, VatssaTrainingMeta::NOT_REQUIRED], true), 422);
        $meta = VatssaTrainingMeta::for($training);
        $wasDone = $meta->theoryDone();

        DB::transaction(function () use ($training, $meta, $state, $scope, $reason, $actor) {
            if ($state === VatssaTrainingMeta::OVERRIDDEN && $scope === 'permanent') {
                foreach ($this->examsFor($training) as $exam) {
                    if (! $this->hasPassed($training->user_id, $exam->rating_id)) {
                        VatssaTheoryResult::create([
                            'user_id' => $training->user_id,
                            'rating_id' => $exam->rating_id,
                            'passed' => true,
                            'finished_at' => now(),
                            'source' => 'override',
                            'override_by' => $actor->id,
                            'override_reason' => $reason,
                        ]);
                    }
                }
            }

            $this->setState($training, $meta, $state, $reason, $actor, $state === VatssaTrainingMeta::OVERRIDDEN ? $scope : null);
        });

        $label = $state === VatssaTrainingMeta::OVERRIDDEN
            ? 'Theory overridden (counts as a pass)'
            : 'Theory set to not required';
        $this->log($training, $label . '. Reason: ' . $reason, $actor);

        if (! $wasDone && $training->status->isOpen()) {
            app(VatssaTrainingMail::class)->send($training, 'theory_passed');
        }
    }

    /**
     * Take a manual state away again; the system state is worked out from the results.
     */
    public function clearManual(Training $training, User $actor): void
    {
        $meta = VatssaTrainingMeta::for($training);
        if (! in_array($meta->theory_state, [VatssaTrainingMeta::OVERRIDDEN, VatssaTrainingMeta::NOT_REQUIRED], true)) {
            return;
        }

        // The pass this override recorded goes with it, or it would count as passed again straight away.
        if ($meta->theory_state === VatssaTrainingMeta::OVERRIDDEN && $meta->override_scope === 'permanent') {
            VatssaTheoryResult::where('user_id', $training->user_id)->where('source', 'override')
                ->whereIn('rating_id', $training->ratings()->pluck('ratings.id'))
                ->where('override_by', $meta->theory_state_by)->where('override_reason', $meta->theory_state_reason)->delete();
        }

        // The old queue date goes with it (Daniël, 2 Dec): if the results show a pass, the day of that pass
        // becomes the queue date, as for everyone else (setState).
        $this->setState($training, $meta, VatssaTrainingMeta::NOT_PASSED, null, $actor, null);
        // Back in the Theory stage: off the priority list.
        if ($meta->mentor_lost_at !== null) {
            $meta->forceFill(['mentor_lost_at' => null, 'priority_reason' => null])->save();
        }
        $this->log($training, 'Theory override removed. The queue date is cleared: the day the theory is passed becomes the new one.', $actor);
        $this->refresh($training, notify: false);
        // Back in the Theory stage (no pass on record to fall back on): the student is told (4 Dec).
        if (! VatssaTrainingMeta::for($training)->refresh()->theoryDone()) {
            app(VatssaTrainingMail::class)->send($training->fresh(), 'theory_reopened');
        }
    }

    /**
     * Ratings changed (In queue or Pre-training only): an override or Not required was for the
     * old ratings, so the new ratings' own passes decide (a pass an override recorded still
     * counts for its rating). A training back in the theory stage loses its mentors.
     */
    public function ratingsChanged(Training $training, ?User $actor): void
    {
        $meta = VatssaTrainingMeta::for($training);
        $exams = $this->examsFor($training);
        if ($meta->isManual()) {
            $passed = $exams->isNotEmpty() && $exams->every(fn (VatssaTheoryExam $exam) => $this->hasPassed($training->user_id, $exam->rating_id));
            // In one step, so a training that stays done keeps its place.
            $this->setState($training, $meta, $passed ? VatssaTrainingMeta::PASSED : VatssaTrainingMeta::NOT_PASSED, null, $actor, null);
            $this->log($training, 'Ratings changed: the theory override no longer applies.' . ($passed ? ' The new ratings are already passed.' : ''), $actor);
        } elseif ($exams->isEmpty() && $meta->theoryDone()) {
            // No exam on the new ratings: it waits until someone sets Not required.
            $this->setState($training, $meta, VatssaTrainingMeta::NOT_PASSED, null, $actor, null);
            $this->log($training, 'Ratings changed: the new ratings have no theory exam.', $actor);
        } else {
            $this->refresh($training);
        }
        $this->detachMentorsIfInTheory($training->fresh(), $actor);
    }

    /**
     * The theory of this training can still change: it is in the Theory stage or on the waiting
     * list and has no mentor. Once it has one, the theory is settled (Daniël, 29 Nov: someone
     * with a mentor never goes back to theory).
     */
    /**
     * Back to the Theory stage (an override undone): everyone on the waiting list or the priority list, including
     * someone who lost their mentor in Active training (Daniël, 4 Dec, replacing 29 Nov). Never with a mentor.
     */
    public function canReturnToTheory(Training $training): bool
    {
        return VatssaTheoryStage::on() && $training->mentors()->count() === 0
            && (VatssaPipelines::isWaiting($training) || VatssaPipelines::isPriority($training));
    }

    public function theoryOpen(Training $training): bool
    {
        if (! VatssaTheoryStage::on()) {
            return $training->status->isOpen(); // the lock is part of the theory stage
        }

        return VatssaPipelines::isWaiting($training) && $training->mentors()->count() === 0;
    }

    /**
     * A training in the theory stage has no mentor.
     */
    public function detachMentorsIfInTheory(Training $training, ?User $actor = null): void
    {
        if ($this->inTheoryStage($training)) {
            // Read again: upstream's form may have just detached them, and the loaded list still has them.
            $this->removeMentors($training, $training->mentors()->get(), $actor);
        }
    }

    /**
     * Move a training to another status in one save, and write the STATUS line to its timeline.
     * Every VATSSA status move goes through here.
     */
    public function moveStatus(Training $training, TrainingStatus $to, ?User $actor = null, ?string $reason = null): void
    {
        $old = $training->status;
        $changes = $training->resolveStatusChanges($to);
        if ($changes === []) {
            return;
        }
        if ($reason !== null) {
            $changes['closed_reason'] = $reason;
        }
        $training->fill($changes)->save();
        TrainingActivityController::create($training->id, 'STATUS', $to->value, $old->value, $actor?->id, $reason);
    }

    /**
     * Take mentors off a training, with a MENTOR line on the timeline for each.
     *
     * @param  iterable<int, User>  $mentors
     */
    public function removeMentors(Training $training, iterable $mentors, ?User $actor = null, ?string $reason = null): void
    {
        foreach ($mentors as $mentor) {
            if (! $training->mentors()->detach($mentor->id)) {
                continue; // already gone: another request removed, logged and emailed them
            }
            TrainingActivityController::create($training->id, 'MENTOR', null, $mentor->id, $actor?->id);
            if ($reason !== null) {
                app(VatssaTrainingMail::class)->sendToMentor($mentor, $training, 'mentor_released', ['reason' => $reason]);
            }
        }
        $training->unsetRelation('mentors');
    }

    /**
     * Put a training on the priority list (ahead of the waiting list): it lost its mentor, or
     * the ATC Training Manager moved it there. Null takes it off.
     */
    public function setPriority(Training $training, ?string $reason, ?User $actor = null): void
    {
        $meta = VatssaTrainingMeta::for($training);
        if ($reason === null) {
            $meta->forceFill(['mentor_lost_at' => null, 'priority_reason' => null])->save();
            $this->log($training, 'Taken off the priority list.', $actor);

            return;
        }
        $meta->forceFill(['mentor_lost_at' => $meta->mentor_lost_at ?? now(), 'priority_reason' => mb_substr($reason, 0, 300)])->save();
        $this->log($training, 'On the priority list: ' . $reason, $actor);
    }

    /**
     * After the mentors of a training changed ($before: the mentor ids before the change): a
     * mentor on the waiting list starts Active training; a changed or removed mentor on a training
     * awaiting its exam takes it back to Active training; any mentor ends the priority list; an
     * Active training left without one goes on it straight away (vatssa:mentor-watch is the safety net).
     */
    public function mentorsChanged(Training $training, ?User $actor = null, ?array $before = null): void
    {
        $meta = VatssaTrainingMeta::peek($training);
        $now = $training->mentors()->pluck('users.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $changed = $before !== null && $now !== collect($before)->map(fn ($id) => (int) $id)->sort()->values()->all();

        // A new or no mentor on a training awaiting its exam: back to Active training, so the new
        // mentor marks it ready again (Daniël, 29 Nov).
        if ($changed && $training->status === TrainingStatus::AWAITING_EXAM) {
            $this->moveStatus($training, TrainingStatus::ACTIVE_TRAINING, $actor);
            $this->log($training, 'Mentor changed: back to Active training; no longer marked ready for the exam.', $actor);
        }

        if ($now !== []) {
            if ($training->status === TrainingStatus::PRE_TRAINING && $meta->theoryDone()) {
                $this->moveStatus($training, TrainingStatus::ACTIVE_TRAINING, $actor);
            }
            if ($meta->exists && $meta->mentor_lost_at !== null) {
                $meta->forceFill(['mentor_lost_at' => null, 'priority_reason' => null])->save();
            }
            // A mentor who was not there before: VATSSA's own "Your mentor is" email (upstream's is held back).
            if ($before !== null && ($added = array_diff($now, array_map('intval', $before))) !== []) {
                $training->unsetRelation('mentors');
                $mail = app(VatssaTrainingMail::class);
                $mail->send($training, 'mentor_assigned');
                // And each new mentor hears about their student (4 Dec).
                foreach (User::whereIn('id', $added)->get() as $newMentor) {
                    $mail->sendToMentor($newMentor, $training, 'mentor_new_student');
                }
            }

            return;
        }

        if ($changed && VatssaPipelines::inTraining($training)) {
            $this->settleActivityCheck($training);
        }
        if ($training->status === TrainingStatus::ACTIVE_TRAINING && $meta->mentor_lost_at === null && ! $meta->isPaused($training)) {
            VatssaTrainingMeta::for($training)->forceFill(['mentor_lost_at' => now(), 'priority_reason' => 'Lost their mentor'])->save();
        }
    }

    /**
     * End an open activity check without closing the training: it is paused, or it lost its mentor.
     */
    public function settleActivityCheck(Training $training): void
    {
        TrainingInterest::where('training_id', $training->id)->whereNull('confirmed_at')
            ->where('expired', InterestStatus::NOT_EXPIRED)->update(['expired' => InterestStatus::CLOSED->value]);
    }

    /**
     * Set a queue date by hand (training.queue.manage), keeping the old one in the history.
     */
    public function setQueueDate(Training $training, Carbon $date, string $reason, User $actor): void
    {
        $meta = VatssaTrainingMeta::for($training);
        VatssaQueueDateChange::create([
            'training_id' => $training->id,
            'old_date' => $meta->queue_date,
            'new_date' => $date,
            'reason' => $reason,
            'changed_by' => $actor->id,
        ]);
        $meta->queue_date = $date;
        $meta->save();
        $this->log($training, 'Queue date set to ' . $date->toEuropeanDate() . '. Reason: ' . $reason, $actor);
    }

    /**
     * Write a line to the training's timeline. The timeline is kept for ever; the
     * system activity log is deleted after 90 days and is never the record.
     */
    public function log(Training $training, string $text, ?User $actor = null): void
    {
        TrainingActivityController::create($training->id, self::ACTIVITY, null, null, $actor?->id, mb_substr($text, 0, 1000));
    }

    /**
     * When the theory of this training was passed: the latest of each of its exams' first pass. Null
     * when an exam has no pass recorded.
     */
    public function passedOn(Training $training): ?Carbon
    {
        $exams = $this->examsFor($training);
        if ($exams->isEmpty()) {
            return null;
        }
        $first = $exams->map(fn (VatssaTheoryExam $e) => VatssaTheoryResult::where('user_id', $training->user_id)
            ->where('rating_id', $e->rating_id)->where('passed', true)->min('finished_at'));

        return $first->contains(null) ? null : Carbon::parse($first->max());
    }

    private function setState(Training $training, VatssaTrainingMeta $meta, string $state, ?string $reason, ?User $actor, ?string $scope): void
    {
        $wasDone = $meta->theoryDone();
        $meta->theory_state = $state;
        $meta->theory_state_reason = $reason;
        $meta->theory_state_by = $actor?->id;
        $meta->theory_state_at = now();
        $meta->override_scope = $scope;

        $isDone = $meta->theoryDone();
        if ($isDone && ! $wasDone && $meta->queue_date === null) {
            // The later of applying and the theory (Daniël, 2 Dec: "that's the date he passed theory"): for a pass,
            // when the last exam was first passed; for an override or Not required, now. Ties: queueOrder().
            $passedOn = $state === VatssaTrainingMeta::PASSED ? $this->passedOn($training) : null;
            $created = Carbon::parse($training->created_at);
            $meta->queue_date = $passedOn && $passedOn->gt($created) ? $passedOn : ($passedOn ? $created : now());
        } elseif (! $isDone) {
            $meta->queue_date = null;
        }
        $meta->save();

        // The cache upstream-facing views read. No model events: a status gate must not fire.
        DB::table('trainings')->where('id', $training->id)->update(['theory_completed' => $isDone]);
        $training->theory_completed = $isDone;

        // In queue = on theory, Pre-training = on the waiting list for a mentor (Daniël, 27 Nov).
        $to = match (true) {
            ! VatssaTheoryStage::on() => null,
            $isDone && ! $wasDone && $training->status === TrainingStatus::IN_QUEUE => TrainingStatus::PRE_TRAINING,
            ! $isDone && $wasDone && $training->status === TrainingStatus::PRE_TRAINING => TrainingStatus::IN_QUEUE,
            // On the priority list after losing a mentor (4 Dec): back to the Theory stage too.
            ! $isDone && $wasDone && $training->status === TrainingStatus::ACTIVE_TRAINING && $training->mentors()->count() === 0 => TrainingStatus::IN_QUEUE,
            default => null,
        };
        if ($to !== null) {
            $this->moveStatus($training, $to, $actor);
        }
    }
}
