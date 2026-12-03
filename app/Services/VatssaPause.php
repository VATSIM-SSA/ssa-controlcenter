<?php

namespace App\Services;

use App\Helpers\TrainingStatus;
use App\Facades\DivisionApi;
use App\Http\Controllers\TrainingActivityController;
use App\Models\Endorsement;
use App\Models\Training;
use App\Models\User;
use App\Models\VatssaTrainingMeta;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * VATSSA: leave of absence is upstream's pause, with an end date and a reason. Pausing
 * and resuming write upstream's own PAUSE lines and paused_length, so the queue maths
 * and the PAUSED badge keep working; upstream's pause tick box keeps working too.
 */
class VatssaPause
{
    /**
     * Why this training cannot be paused, or null.
     */
    public function whyNot(Training $training): ?string
    {
        // Only Active training and Awaiting exam: in the Theory stage or on the waiting list there is
        // nothing to pause (Daniël, 29 Nov); close the training instead.
        if (! VatssaPipelines::inTraining($training)) {
            return 'Only a training in Active training can be paused. In the Theory stage or on the waiting list, close it instead.';
        }

        // Not while the exam is being scheduled (Daniël, 2 Dec): staff undo that by hand first, so it is not forgotten.
        if ($training->status === TrainingStatus::AWAITING_EXAM && ! VatssaTrainingMeta::peek($training)->isPaused($training)) {
            return 'A training in Awaiting exam cannot be paused. First cancel the CPT with Events and the examiner, then press "Mark not ready for exam", and then pause it.';
        }

        // Nor without a mentor, such as on the priority list (Daniël, 30 Nov). Leave that already started is not affected.
        return VatssaTheoryStage::on() && $training->mentors->isEmpty() && ! VatssaTrainingMeta::peek($training)->isPaused($training)
            ? 'A training without a mentor cannot be paused. Assign a mentor first, or decline the leave request if there is one.' : null;
    }

    /**
     * Pause until a date. With a mentor, staff choose: keep the mentor (they are told), or
     * release them (they are told). Without a mentor, the training joins the priority list on
     * the day the pause ends, not before (Daniël, 30 Nov).
     */
    public function pause(Training $training, Carbon $until, string $reason, ?User $actor, bool $releaseMentor = false): void
    {
        // All or nothing: a half-saved pause would have no end date and never resume. Emails follow.
        DB::transaction(function () use ($training, $until, $reason, $actor) {
            if (! $training->paused_at) {
                $training->paused_at = now();
                $training->save();
                TrainingActivityController::create($training->id, 'PAUSE', 1, null, $actor?->id);
            }

            $meta = VatssaTrainingMeta::for($training);
            $meta->forceFill(['paused_until' => $until->toDateString(), 'pause_reason' => $reason])->save();
            // A pause is an answer to any open activity check: it must not close the training while paused.
            app(VatssaTheory::class)->settleActivityCheck($training);
            if ($training->status === TrainingStatus::ACTIVE_TRAINING && $meta->mentor_lost_at !== null) {
                $meta->forceFill(['mentor_lost_at' => null, 'priority_reason' => null])->save();
                app(VatssaTheory::class)->log($training, 'Off the priority list while paused. It joins again when the pause ends.', $actor);
            }
            app(VatssaTheory::class)->log($training, 'Paused until ' . $until->toEuropeanDate() . '. Reason: ' . $reason, $actor);
            $this->endSolo($training, $actor);
        });
        $mail = app(VatssaTrainingMail::class);
        $mail->send($training->fresh(), 'paused', ['reason' => $reason, 'pause_until' => $until->toEuropeanDate()]);

        $mentors = $training->mentors()->get();
        if ($mentors->isEmpty()) {
            return;
        }
        if ($releaseMentor) {
            $theory = app(VatssaTheory::class);
            $theory->removeMentors($training, $mentors, $actor, 'The training is paused until ' . $until->toEuropeanDate() . '.');
            $theory->mentorsChanged($training, $actor, $mentors->pluck('id')->all()); // Awaiting exam goes back to Active
            $mail->send($training, 'mentor_changed_paused', ['pause_until' => $until->toEuropeanDate()]);
        } else {
            foreach ($mentors as $mentor) {
                $mail->sendToMentor($mentor, $training, 'student_paused', ['reason' => $reason, 'pause_until' => $until->toEuropeanDate()]);
            }
        }
    }

    /**
     * Leave ends the student's solo (Daniël, 2 Dec, as all three policy documents say). The paused
     * email tells the student, so upstream's own revoked email is not sent as well.
     */
    private function endSolo(Training $training, ?User $actor): void
    {
        $solos = Endorsement::where('user_id', $training->user_id)->where('type', 'SOLO')->where('revoked', false)->where('expired', false)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>', now()))->get();
        foreach ($solos as $solo) {
            DivisionApi::revokeSoloEndorsement($solo);
            $solo->forceFill(['revoked' => true, 'revoked_by' => $actor?->id, 'valid_to' => now()])->save();
            app(VatssaTheory::class)->log($training, 'Solo endorsement ended: the training is paused.', $actor);
        }
    }

    public function resume(Training $training, ?User $actor): void
    {
        $meta = VatssaTrainingMeta::for($training);
        if (! $meta->isPaused($training)) {
            return; // sent twice, or from an old page
        }
        if ($training->status->isClosed()) {
            $meta->forceFill(['paused_until' => null, 'pause_reason' => null])->save();

            return; // closed while paused: nothing resumes and nobody is emailed
        }
        // The day the leave ended: its end date, or today when staff resume it early.
        $ended = $meta->paused_until?->isPast() ? $meta->paused_until->copy()->startOfDay() : now();

        if ($training->paused_at) {
            $training->paused_length = (int) $training->paused_length + (int) Carbon::parse($training->paused_at)->diffInSeconds(now(), true);
            $training->paused_at = null;
            $training->save();
            TrainingActivityController::create($training->id, 'PAUSE', 0, null, $actor?->id);
        }

        VatssaTrainingMeta::for($training)->forceFill(['paused_until' => null, 'pause_reason' => null])->save();
        if ($training->status === TrainingStatus::ACTIVE_TRAINING && ! $training->mentors()->exists()) {
            VatssaTrainingMeta::for($training)->forceFill(['mentor_lost_at' => $ended, 'priority_reason' => 'Back from leave, needs a mentor'])->save();
            app(VatssaTheory::class)->log($training, 'On the priority list: back from leave, needs a mentor.', $actor);
        }
        app(VatssaTrainingMail::class)->send($training->fresh(), 'resumed');
        foreach ($training->mentors()->get() as $mentor) {
            app(VatssaTrainingMail::class)->sendToMentor($mentor, $training, 'student_resumed');
        }
    }

    /**
     * Daily: resume every training whose end date has come.
     */
    public function resumeDue(): int
    {
        $due = VatssaTrainingMeta::whereNotNull('paused_until')->whereDate('paused_until', '<=', today())->pluck('training_id');
        $count = 0;
        foreach (Training::whereIn('id', $due)->get() as $training) {
            $this->resume($training, null);
            $count++;
        }

        return $count;
    }
}
