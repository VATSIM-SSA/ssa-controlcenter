<?php

namespace App\Console\Commands;

use App\Helpers\InterestStatus;
use App\Helpers\TrainingStatus;
use App\Models\TrainingInterest;
use App\Models\VatssaTrainingMeta;
use App\Notifications\TrainingClosedNotification;
use App\Notifications\TrainingInterestNotification;
use App\Services\VatssaTheory;
use App\Services\VatssaTheoryStage;
use Illuminate\Console\Command;

/**
 * VATSSA: follows up the interest checks staff send to students with a mentor ("Check activity").
 * Upstream's own command only follows up the Theory stage and the waiting list. Same rules as
 * upstream: one reminder a week before the deadline; not answered by the deadline, the training
 * closes (and loses its mentor) and the student is told.
 */
class VatssaInterestWatch extends Command
{
    protected $signature = 'vatssa:interest-watch';

    protected $description = 'Remind about, and close trainings for, unanswered interest checks on trainings in progress';

    public function handle(VatssaTheory $theory): int
    {
        if (! VatssaTheoryStage::on()) {
            return self::SUCCESS;
        }

        $reason = 'Continued training interest was not confirmed within deadline.';
        $open = TrainingInterest::whereNull('confirmed_at')->where('expired', InterestStatus::NOT_EXPIRED)
            ->whereHas('training', fn ($q) => $q->whereIn('status', [TrainingStatus::ACTIVE_TRAINING->value, TrainingStatus::AWAITING_EXAM->value]))
            ->with('training.user')->get();

        foreach ($open as $interest) {
            $training = $interest->training;
            if (VatssaTrainingMeta::peek($training)->isPaused($training)) {
                continue; // a pause settles the check (VatssaPause); this covers a pause made outside it
            }
            if (! $training->mentors()->exists()) {
                $theory->settleActivityCheck($training); // the check was about training with a mentor

                continue;
            }
            if ($interest->deadline->isPast()) {
                $theory->moveStatus($training, TrainingStatus::CLOSED_BY_SYSTEM, null, $reason);
                $interest->forceFill(['expired' => InterestStatus::EXPIRED])->save();
                $training->user->notify(new TrainingClosedNotification($training, TrainingStatus::CLOSED_BY_SYSTEM, $reason));
                $this->info('Closed training ' . $training->id);
            } elseif ($interest->deadline->diffInDays(now(), true) <= 7 && $interest->updated_at->equalTo($interest->created_at)) {
                $interest->touch(); // marks the reminder as sent
                $training->user->notify(new TrainingInterestNotification($training, $interest, true));
                $this->info('Reminded training ' . $training->id);
            }
        }

        return self::SUCCESS;
    }
}
