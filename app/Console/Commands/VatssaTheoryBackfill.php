<?php

namespace App\Console\Commands;

use App\Helpers\TrainingStatus;
use App\Http\Controllers\TrainingActivityController;
use App\Models\Training;
use App\Models\VatssaTheoryExam;
use App\Models\VatssaTheoryResult;
use App\Models\VatssaTrainingMeta;
use App\Services\VatssaTheoryStage;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * VATSSA: bring existing open trainings into the theory stage, once, before the stage is on.
 * Sends no email. The rules (Daniël, 2 Dec):
 *
 * 1. In queue or Pre-training with no theory (no old tick, no passed exam): In queue, the
 *    Theory stage. A mentor it still has is taken off: the Theory stage has none.
 * 2. In queue or Pre-training with theory done: Pre-training, the waiting list. The queue date is
 *    the later of the application and the day the theory was done (its first pass, or its tick).
 *    One that still has a mentor moves to Active training with that mentor.
 * 3. On the waiting list, and had a mentor assigned before: the priority list.
 * 4. Active training or Awaiting exam without a mentor (and not paused): the priority list.
 * 5. Active training or Awaiting exam: theory done. Passed if the exams were passed, otherwise
 *    Overridden for this training ("Marked before the Moodle link").
 *
 * Runs only while the stage is off (a dry run any time). Running it twice before go-live is safe: a
 * theory state already set by a pass or by hand is kept, and so are queue dates.
 */
class VatssaTheoryBackfill extends Command
{
    protected $signature = 'vatssa:theory-backfill {--dry-run : Show what would change, change nothing}';

    protected $description = 'Bring existing open trainings into the theory stage, without emails';

    public function handle(): int
    {
        // Once the stage is on, trainings move through it themselves: a second run could undo that.
        if (VatssaTheoryStage::on() && ! $this->option('dry-run')) {
            $this->error('The theory stage is already on. The backfill runs once, before VATSSA_THEORY_STAGE is turned on. Nothing was changed.');

            return self::FAILURE;
        }

        $exams = VatssaTheoryExam::where('active', true)->get()->keyBy('rating_id');
        $rows = [];

        foreach (Training::where('status', '>=', TrainingStatus::IN_QUEUE->value)->with(['ratings', 'mentors'])->orderBy('id')->get() as $training) {
            $plan = $this->plan($training, $exams);
            $rows[] = [$training->id, $training->user_id, $training->status->label(), $plan['to']->label(), $plan['label'],
                $plan['queue']?->toDateString() ?? '', $plan['note']];
            if (! $this->option('dry-run')) {
                DB::transaction(fn () => $this->apply($training, $plan));
            }
        }

        $this->table(['Training', 'CID', 'Now', 'Becomes', 'Theory', 'Queue date', 'Also'], $rows);
        $this->info(($this->option('dry-run') ? 'Would bring in ' : 'Brought in ') . count($rows) . ' training(s). No emails are sent.');

        return self::SUCCESS;
    }

    /**
     * What happens to one training.
     *
     * @param  Collection<int, VatssaTheoryExam>  $exams
     * @return array<string, mixed>
     */
    private function plan(Training $training, Collection $exams): array
    {
        $existing = VatssaTrainingMeta::find($training->id);
        $keep = $existing && $existing->theoryDone();
        [$doneAt, $source] = $keep
            ? [Carbon::parse($existing->theory_state_at ?? $training->created_at), $existing->theory_state]
            : $this->theoryDone($training, $exams);
        $state = $keep ? $existing->theory_state : ($source === 'pass' ? VatssaTrainingMeta::PASSED : VatssaTrainingMeta::OVERRIDDEN);
        $hasMentor = $training->mentors->isNotEmpty();
        $queue = $existing?->queue_date ? Carbon::parse($existing->queue_date) : $this->queueDate($training, $doneAt);
        $base = ['keep' => $keep, 'state' => $state, 'since' => $doneAt, 'queue' => $queue, 'priority' => null,
            'priorityReason' => null, 'dropMentors' => false, 'reason' => $source === 'tick' ? 'Marked before the Moodle link' : null];

        // Rules 4 and 5: in training, the theory is done whatever the records say.
        if (in_array($training->status, [TrainingStatus::ACTIVE_TRAINING, TrainingStatus::AWAITING_EXAM], true)) {
            $lost = ! $hasMentor && ! $training->paused_at;
            if ($doneAt === null) {
                [$base['state'], $base['since'], $base['reason']] = [VatssaTrainingMeta::OVERRIDDEN, null, 'Marked before the Moodle link'];
                $base['queue'] = $existing?->queue_date ? Carbon::parse($existing->queue_date) : $this->queueDate($training, Carbon::parse($training->started_at ?? $training->created_at));
            }

            return [...$base, 'to' => $training->status, 'label' => VatssaTrainingMeta::label($base['state']),
                'priority' => $lost ? ($existing?->mentor_lost_at ?? $this->mentorLeftAt($training)) : null,
                'priorityReason' => $lost ? 'Lost their mentor' : null,
                'note' => $lost ? 'Priority list: no mentor' : ''];
        }

        // Rule 1: no theory, so the Theory stage.
        if ($doneAt === null) {
            return [...$base, 'to' => TrainingStatus::IN_QUEUE, 'state' => VatssaTrainingMeta::NOT_PASSED, 'label' => 'Not passed',
                'reason' => VatssaTrainingMeta::BACKFILLED, 'queue' => null, 'dropMentors' => $hasMentor,
                'note' => $hasMentor ? 'Mentor taken off: ' . $training->mentors->pluck('name')->implode(', ') : ''];
        }

        // Rules 2 and 3: theory done, so the waiting list, the priority list, or Active training with its mentor.
        $priority = ! $hasMentor && $this->hadMentor($training);

        return [...$base, 'to' => $hasMentor ? TrainingStatus::ACTIVE_TRAINING : TrainingStatus::PRE_TRAINING,
            'label' => VatssaTrainingMeta::label($state),
            'priority' => $priority ? ($existing?->mentor_lost_at ?? $this->mentorLeftAt($training)) : null,
            'priorityReason' => $priority ? 'Had a mentor before' : null,
            'note' => $hasMentor ? 'Has a mentor: Active training' : ($priority ? 'Priority list: had a mentor before' : '')];
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function apply(Training $training, array $plan): void
    {
        $meta = VatssaTrainingMeta::find($training->id) ?? new VatssaTrainingMeta(['training_id' => $training->id]);
        $done = in_array($plan['state'], VatssaTrainingMeta::DONE, true);
        if (! $plan['keep']) {
            $meta->forceFill([
                'theory_state' => $plan['state'],
                'theory_state_reason' => $plan['reason'],
                'theory_state_by' => null,
                'theory_state_at' => $plan['since'] ?? now(),
                'override_scope' => $plan['state'] === VatssaTrainingMeta::OVERRIDDEN ? 'training' : null,
            ]);
        }
        $meta->forceFill([
            'queue_date' => $done ? $plan['queue'] : null,
            'mentor_lost_at' => $plan['priority'],
            'priority_reason' => $plan['priorityReason'],
            // In the Theory stage the automation enrols it, silently (BACKFILLED). Past it there is nothing to enrol.
            'enrolled' => $done || (bool) $meta->enrolled,
            'attempts_reset' => true,
            'moodle_sync_state' => $done ? 'skipped' : ($meta->moodle_sync_state ?? 'pending'),
        ])->save();
        DB::table('trainings')->where('id', $training->id)->update(['theory_completed' => $done]);

        foreach ($plan['dropMentors'] ? $training->mentors : [] as $mentor) {
            $training->mentors()->detach($mentor->id);
            TrainingActivityController::create($training->id, 'MENTOR', null, $mentor->id, null);
        }

        if ($plan['to'] !== $training->status) {
            $old = $training->status;
            // Quietly: no gate, no email, no mentor change. The stage is not on yet.
            $training->fill($training->resolveStatusChanges($plan['to']))->saveQuietly();
            TrainingActivityController::create($training->id, 'STATUS', $plan['to']->value, $old->value, null, 'Theory stage go-live');
        }
    }

    /**
     * When the theory was done, and how: the day the last of its exams was first passed ("pass"),
     * else the old tick ("tick", dated by its timeline line, or the training's creation). [null, null]: not done.
     *
     * @param  Collection<int, VatssaTheoryExam>  $exams
     * @return array{0: ?Carbon, 1: ?string}
     */
    private function theoryDone(Training $training, Collection $exams): array
    {
        $needed = $training->ratings->pluck('id')->filter(fn ($id) => $exams->has($id))->values();
        if ($needed->isNotEmpty()) {
            $firstPass = $needed->map(fn ($id) => VatssaTheoryResult::where('user_id', $training->user_id)->where('rating_id', $id)
                ->where('passed', true)->min('finished_at'));
            if ($firstPass->every(fn ($at) => $at !== null)) {
                return [Carbon::parse($firstPass->max()), 'pass'];
            }
        }

        if (! $training->theory_completed) {
            return [null, null];
        }
        $ticked = DB::table('training_activity')->where('training_id', $training->id)->where('type', 'THEORY')
            ->where('new_data', 1)->max('created_at');

        return [Carbon::parse($ticked ?? $training->created_at), 'tick'];
    }

    /** The later of the application and the theory: the place on the waiting list. */
    private function queueDate(Training $training, ?Carbon $doneAt): ?Carbon
    {
        if ($doneAt === null) {
            return null;
        }
        $applied = Carbon::parse($training->created_at);

        return $doneAt->gt($applied) ? $doneAt : $applied;
    }

    private function hadMentor(Training $training): bool
    {
        return DB::table('training_activity')->where('training_id', $training->id)->where('type', 'MENTOR')->whereNotNull('new_data')->exists();
    }

    /** The priority list is in the order people joined it: when the last mentor left, else now. */
    private function mentorLeftAt(Training $training): Carbon
    {
        $at = DB::table('training_activity')->where('training_id', $training->id)->where('type', 'MENTOR')
            ->whereNull('new_data')->whereNotNull('old_data')->max('created_at');

        return $at ? Carbon::parse($at) : now();
    }
}
