<?php

namespace App\Console\Commands;

use App\Helpers\TrainingStatus;
use App\Models\Training;
use App\Models\VatssaTrainingMeta;
use App\Services\VatssaMoodleClient;
use App\Services\VatssaMoodleException;
use App\Services\VatssaTheoryFlow;
use App\Services\VatssaTheoryStage;
use Illuminate\Console\Command;

/**
 * VATSSA: the backup for the Moodle plugin's pushes. Pulls the attempts of every
 * student in the theory stage, and retries enrolments that failed or had no account.
 */
class VatssaTheorySync extends Command
{
    protected $signature = 'vatssa:theory-sync {--retry-only : Only retry failed and pending enrolments}';

    protected $description = 'Pull theory exam attempts from Moodle and retry failed enrolments';

    public function handle(VatssaMoodleClient $moodle, VatssaTheoryFlow $flow): int
    {
        if (! VatssaTheoryStage::on()) {
            return self::SUCCESS; // stage off: no meta rows, so the backfill still sees these trainings
        }
        if (! $moodle->configured()) {
            $this->warn('Moodle is not configured; nothing to do.');

            return self::SUCCESS;
        }

        $open = Training::whereIn('status', [TrainingStatus::IN_QUEUE->value, TrainingStatus::PRE_TRAINING->value])->with('ratings')->get();
        foreach ($open as $training) {
            $meta = VatssaTrainingMeta::for($training);

            if ($meta->needsEnrolment() && VatssaTheoryStage::automation()) {
                $flow->retry($training);
            }

            if ($this->option('retry-only') || $meta->fresh()->theoryDone()) {
                continue;
            }

            try {
                $flow->pullAttempts($training);
            } catch (VatssaMoodleException $e) {
                $this->warn('Training ' . $training->id . ': ' . $e->getMessage());
            }
            // No exam linked, sync failing, out of attempts: a special task each (4 Dec).
            $flow->flagProblems($training->fresh());
        }

        return self::SUCCESS;
    }
}
