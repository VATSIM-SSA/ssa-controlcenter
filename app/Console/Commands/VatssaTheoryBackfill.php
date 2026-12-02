<?php

namespace App\Console\Commands;

use App\Helpers\TrainingStatus;
use App\Models\Training;
use App\Models\VatssaTrainingMeta;
use App\Services\VatssaTheoryStage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * VATSSA: bring existing open trainings into the theory stage, once. Sends no email.
 * Run it before turning VATSSA_THEORY_AUTOMATION on.
 *
 * - The old manual theory mark, or Active and Awaiting exam: Overridden (this
 *   training), reason "Marked before the Moodle link", queue date from its existing
 *   dates, so nobody jumps the list.
 * - Pre-training with a mentor and no mark: listed, and nothing runs until --with-mentors says
 *   which it is, because the theory stage would otherwise remove those mentors.
 * - Every other open training: Not passed; vatssa:theory-sync then reads Moodle.
 */
class VatssaTheoryBackfill extends Command
{
    protected $signature = 'vatssa:theory-backfill {--dry-run : Show what would change, change nothing}
        {--with-mentors= : Pre-training with a mentor and no theory mark: "past" keeps the mentor (theory done), "theory" lets the Theory stage remove them}';

    protected $description = 'Bring existing open trainings into the theory stage, without emails';

    public function handle(): int
    {
        $choice = $this->option('with-mentors');
        if ($choice !== null && ! in_array($choice, ['past', 'theory'], true)) {
            $this->error('--with-mentors must be "past" or "theory".');

            return self::FAILURE;
        }

        $open = Training::where('status', '>=', 0)->withCount('mentors')->get();
        $undecided = $open->filter(fn (Training $t) => $t->status === TrainingStatus::PRE_TRAINING && $t->mentors_count > 0
            && ! $t->theory_completed && ! VatssaTrainingMeta::find($t->id)?->theoryDone());
        if ($undecided->isNotEmpty() && $choice === null) {
            $this->warn('Pre-training with a mentor but no theory mark. The theory stage would remove these mentors:');
            $this->table(['Training', 'CID'], $undecided->map(fn (Training $t) => [$t->id, $t->user_id])->values()->all());
            if (! $this->option('dry-run')) {
                $this->error('Nothing was changed. Run it again with --with-mentors=past or --with-mentors=theory.');

                return self::FAILURE;
            }
        }

        $rows = [];
        foreach ($open as $training) {
            $existing = VatssaTrainingMeta::find($training->id);
            $pastTheory = (bool) $training->theory_completed || $training->status->value >= 2
                || ($choice === 'past' && $undecided->contains('id', $training->id));

            // A row already there is kept, unless it says Not passed for a training that is
            // past theory: rows made by a page view or a job before the backfill ran.
            if ($existing && ($existing->theoryDone() || ! $pastTheory)) {
                // Made before go-live (a Discord override, say): still enrol it silently.
                if (! $this->option('dry-run') && ! VatssaTheoryStage::on() && ! $existing->theoryDone() && ! $existing->enrolled && $existing->theory_state_reason === null) {
                    $existing->forceFill(['theory_state_reason' => VatssaTrainingMeta::BACKFILLED, 'attempts_reset' => true, 'enrolled' => $training->status === TrainingStatus::PRE_TRAINING])->save();
                }

                continue;
            }

            $rows[] = [$training->id, $training->user_id, $training->status->label(), $pastTheory ? 'Overridden (legacy)' : 'Not passed'];
            if ($this->option('dry-run')) {
                continue;
            }

            // In Pre-training a student was enrolled by hand already; In queue ones are
            // enrolled by the automation, silently (BACKFILLED).
            VatssaTrainingMeta::updateOrCreate(['training_id' => $training->id], [
                'theory_state' => $pastTheory ? VatssaTrainingMeta::OVERRIDDEN : VatssaTrainingMeta::NOT_PASSED,
                'theory_state_reason' => $pastTheory ? 'Marked before the Moodle link' : VatssaTrainingMeta::BACKFILLED,
                'theory_state_at' => now(),
                'override_scope' => $pastTheory ? 'training' : null,
                'queue_date' => $pastTheory ? ($training->started_at ?? $training->created_at) : null,
                'enrolled' => $pastTheory || $training->status->value === 1,
                'attempts_reset' => true,
                'moodle_sync_state' => $pastTheory ? 'skipped' : 'pending',
                // An Active training with no mentor today: already waiting, no "mentor changed" email.
                'mentor_lost_at' => $training->status->value === 2 && $training->mentors_count === 0 && ! $training->paused_at ? now() : null,
            ]);
            DB::table('trainings')->where('id', $training->id)->update(['theory_completed' => $pastTheory]);
        }

        $this->table(['Training', 'CID', 'Status', 'Theory'], $rows);
        $this->info(($this->option('dry-run') ? 'Would change ' : 'Changed ') . count($rows) . ' training(s).');

        return self::SUCCESS;
    }
}
