<?php

namespace App\Console\Commands;

use App\Helpers\TrainingStatus;
use App\Models\Training;
use App\Models\VatssaTrainingMeta;
use App\Services\VatssaTheory;
use App\Services\VatssaTheoryStage;
use App\Services\VatssaTrainingMail;
use Illuminate\Console\Command;

/**
 * VATSSA: an Active training with no mentor has lost its mentor. Mentor changes are
 * pivot writes and fire no model events, so this looks every five minutes. The
 * moment is stored: "Needs a new mentor" is ordered by it, per rating. A training
 * reopened into Active without a mentor is caught the same way.
 */
class VatssaMentorWatch extends Command
{
    protected $signature = 'vatssa:mentor-watch';

    protected $description = 'Mark Active trainings that have lost their mentor';

    public function handle(VatssaTheory $theory, VatssaTrainingMail $mail): int
    {
        if (! VatssaTheoryStage::on()) {
            return self::SUCCESS;
        }

        $active = Training::where('status', TrainingStatus::ACTIVE_TRAINING->value)->withCount('mentors')->get();
        foreach ($active as $training) {
            $meta = VatssaTrainingMeta::peek($training);
            // Only a training that has had a mentor can lose one (a reopened one has: closing detached it).
            // On leave, it joins when the leave ends (VatssaPause::resume), not now.
            $hadMentor = $training->mentors_count === 0 && $meta->mentor_lost_at === null && ! $meta->isPaused($training)
                && $training->activities()->where('type', 'MENTOR')->whereNotNull('new_data')->exists();
            if ($hadMentor) {
                $meta = VatssaTrainingMeta::for($training);
                $meta->forceFill(['mentor_lost_at' => now(), 'priority_reason' => 'Lost their mentor'])->save();
                $theory->settleActivityCheck($training);
                $theory->log($training, 'Mentor lost: on the priority list for the next free mentor of this rating.');
                $mail->send($training, 'mentor_changed');
            } elseif (($training->mentors_count > 0 || $meta->isPaused($training)) && $meta->mentor_lost_at !== null) {
                $meta->forceFill(['mentor_lost_at' => null, 'priority_reason' => null])->save();
            }
        }

        // Repair a mentor in the wrong stage (an import, a seed, a path outside the training page):
        // a mentor on the waiting list starts Active training; the Theory stage has no mentor.
        $misplaced = Training::whereIn('status', [TrainingStatus::IN_QUEUE->value, TrainingStatus::PRE_TRAINING->value])->has('mentors')->with('mentors')->get();
        foreach ($misplaced as $training) {
            if ($training->status === TrainingStatus::PRE_TRAINING && VatssaTrainingMeta::peek($training)->theoryDone()) {
                $theory->mentorsChanged($training);
                $theory->log($training, 'Had a mentor on the waiting list: moved to Active training.');
            } else {
                $theory->removeMentors($training, $training->mentors, null, 'The student has not finished the theory stage yet.');
                $theory->log($training, 'Mentor removed: the theory stage comes first.');
            }
        }

        // The priority list is Active (lost a mentor) and Pre-training (moved there); anything else leaves it.
        VatssaTrainingMeta::whereNotNull('mentor_lost_at')
            ->whereIn('training_id', Training::whereNotIn('status', [TrainingStatus::ACTIVE_TRAINING->value, TrainingStatus::PRE_TRAINING->value])->select('id'))
            ->update(['mentor_lost_at' => null, 'priority_reason' => null]);

        return self::SUCCESS;
    }
}
