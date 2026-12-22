<?php

namespace App\Console\Commands;

use App\Helpers\TaskStatus;
use App\Helpers\TrainingStatus;
use App\Helpers\VatsimRating;
use App\Http\Controllers\TrainingActivityController;
use App\Models\Endorsement;
use App\Models\Task;
use App\Models\Training;
use App\Models\VatssaArchivedExamResult;
use App\Models\VatssaRequest;
use App\Models\VatssaTheoryExam;
use App\Models\VatssaTheoryResult;
use App\Models\VatssaTrainingMeta;
use App\Services\VatssaDiscordGate;
use App\Services\VatssaMoodleClient;
use App\Services\VatssaMoodleException;
use App\Services\VatssaTheory;
use App\Services\VatssaTheoryFlow;
use App\Services\VatssaTheoryStage;
use App\Services\VatssaTrainingRules;
use App\Tasks\Types\RatingUpgrade;
use App\Tasks\Types\SoloEndorsement;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * VATSSA: bring existing open trainings into the theory stage, once, before the stage is on.
 * Sends no email. The rules (Daniël, 2 Dec):
 *
 * 1. In queue or Pre-training with no theory (no old tick, no passed exam): In queue, the
 *    Theory stage. A mentor it still has is taken off: the Theory stage has none.
 * 2. In queue or Pre-training with theory done: Pre-training, the waiting list. The queue date is
 *    the later of the application and the day the exam was first passed in Moodle. The attempts
 *    are read from Moodle first (4 Dec). An old tick without a pass in Moodle gives no date: the
 *    queue date is then the application, and a special task asks staff to check it.
 *    One that still has a mentor moves to Active training with that mentor.
 * 3. On the waiting list, and had a mentor assigned before: the priority list.
 * 4. Active training or Awaiting exam without a mentor (and not paused): the priority list.
 * 5. Active training or Awaiting exam: theory done. Passed if the exams were passed, otherwise
 *    Overridden for this training ("Marked before the Moodle link").
 *
 * An old exam pass (vatssa:theory-import-old, 4 Dec) counts here, and only here: an open training
 * whose rating has no pass in the current exam, but a pass in the old one, gets Pass by override for this
 * training, dated the old pass, and keeps its place. For anyone who applies later it stays a record.
 *
 * What else needs a person is raised as a special task (4 Dec): a pause with no end date, more than one
 * mentor, an active solo on a training going back to the Theory stage, a tick with no pass in Moodle, in
 * training with no theory on record (Pass by override set), not on the VATSSA Discord, a training that breaks
 * the training type rules. Upstream's open tasks move over as requests, as they are; the old ones are declined.
 *
 * Runs only while the stage is off (a dry run any time). Running it twice before go-live is safe: a
 * theory state already set by a pass or by hand is kept, and so are queue dates.
 */
class VatssaTheoryBackfill extends Command
{
    protected $signature = 'vatssa:theory-backfill {--dry-run : Show what would change, change nothing} {--skip-moodle : Do not read the attempts from Moodle first}';

    protected $description = 'Bring existing open trainings into the theory stage, without emails';

    /** The old-exam import and the backfill never run at the same time (Sourcery, PR 70). */
    public const LOCK = VatssaTheoryImportOld::LOCK;

    public function handle(): int
    {
        // Six hours: far longer than either run takes (minutes), and a crashed run still frees it (Sourcery, PR 75).
        $lock = Cache::lock(self::LOCK, 6 * 3600);
        if (! $lock->get()) {
            $this->error('An old-exam import or the backfill is already running. Nothing was changed; run this again when it ends.');

            return self::FAILURE;
        }
        try {
            return $this->work();
        } finally {
            $lock->release();
        }
    }

    private function work(): int
    {
        // Once the stage is on, trainings move through it themselves: a second run could undo that.
        if (VatssaTheoryStage::on() && ! $this->option('dry-run')) {
            $this->error('The theory stage is already on. The backfill runs once, before VATSSA_THEORY_STAGE is turned on. Nothing was changed.');

            return self::FAILURE;
        }

        $exams = VatssaTheoryExam::where('active', true)->get()->keyBy('rating_id');
        $rows = [];
        $trainings = Training::where('status', '>=', TrainingStatus::IN_QUEUE->value)->with(['ratings', 'mentors', 'user'])->orderBy('id')->get();

        // The real pass dates (4 Dec): read every student's attempts from Moodle first. With the stage off
        // they are only stored; nothing else changes. A dry run reads them too, so it shows the real dates,
        // inside a transaction that is rolled back at the end: it leaves nothing behind, and can run on production.
        if ($this->option('dry-run')) {
            DB::beginTransaction();
        }
        if (! $this->option('skip-moodle')) {
            if (! app(VatssaMoodleClient::class)->configured()) {
                $this->warn('Moodle is not configured: no attempts read, so theory dates come only from results already in CC.');
            } elseif ($exams->isEmpty()) {
                $this->warn('No theory exam is linked yet (Admin, Theory exams): no attempts read. Link the exams first.');
            } else {
                $this->info('Reading attempts from Moodle for ' . $trainings->count() . ' training(s)...');
                foreach ($trainings as $training) {
                    try {
                        app(VatssaTheoryFlow::class)->pullAttempts($training);
                    } catch (VatssaMoodleException $e) {
                        $this->warn('Training ' . $training->id . ' (CID ' . $training->user_id . '): ' . $e->getMessage());
                    }
                }
            }
        }

        foreach ($trainings as $training) {
            $plan = $this->plan($training, $exams);
            $rows[] = [$training->id, $training->user_id, $training->status->label(), $plan['to']->label(),
                $plan['label'] . ($plan['reason'] === VatssaTrainingMeta::OLD_EXAM ? ' (old exam)' : ''),
                $plan['queue']?->toDateString() ?? '', implode('; ', array_filter([$plan['note'], ...$plan['tasks']]))];
            if (! $this->option('dry-run')) {
                DB::transaction(fn () => $this->apply($training, $plan));
            }
        }

        $this->table(['Training', 'CID', 'Now', 'Becomes', 'Theory', 'Queue date', 'Also'], $rows);
        $moved = $this->moveOldTasks((bool) $this->option('dry-run'));
        $this->info(($this->option('dry-run') ? 'Would move ' : 'Moved ') . $moved . ' open upstream task(s) over as requests.');
        if ($this->option('dry-run')) {
            DB::rollBack(); // the Moodle results it read go too
        }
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
            'priorityReason' => null, 'dropMentors' => false, 'reason' => $source === 'tick' ? 'Marked before the Moodle link' : null,
            'tasks' => $this->oddities($training, $source)];
        if ($source === 'archive' && ! $keep) {
            $base['reason'] = VatssaTrainingMeta::OLD_EXAM;
        }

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
                'theory_state_at' => $plan['reason'] === 'Marked before the Moodle link' ? null : ($plan['since'] ?? now()),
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

        // What needs a person, as special tasks (4 Dec). Raised once: a second run finds them open.
        foreach ($plan['tasks'] as $text) {
            if (! VatssaRequest::open()->where('training_id', $training->id)->where('type', 'other')->where('message', $text)->exists()) {
                VatssaRequest::create(['training_id' => $training->id, 'user_id' => $training->user_id, 'type' => 'other', 'message' => $text, 'created_by' => 0]);
            }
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
            // An open training at go-live keeps an old exam pass, by override (4 Dec).
            $withOld = $needed->map(fn ($id, $i) => $firstPass[$i] ?? VatssaArchivedExamResult::where('user_id', $training->user_id)
                ->where('rating_id', $id)->where('passed', true)->min('finished_at'));
            if ($withOld->every(fn ($at) => $at !== null)) {
                return [Carbon::parse($withOld->max()), 'archive'];
            }
        }

        if (! $training->theory_completed) {
            return [null, null];
        }

        // The old tick says nothing reliable about when (Daniël, 4 Dec): no theory date, and the queue date
        // falls back to the application, which keeps upstream's own order.
        return [Carbon::parse($training->created_at), 'tick'];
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

    /**
     * What CC cannot settle by itself at go-live, for a person to look at (Daniël, 4 Dec).
     *
     * @return array<int, string>
     */
    private function oddities(Training $training, ?string $source): array
    {
        $tasks = [];
        if ($training->paused_at && ! VatssaTrainingMeta::find($training->id)?->paused_until) {
            $tasks[] = 'Migration: paused before the theory stage, with no end date, so it never resumes by itself. Resume it, then pause it again with an end date if the leave goes on.';
        }
        if ($training->mentors->count() > 1) {
            $tasks[] = 'Migration: this training has ' . $training->mentors->count() . ' mentors (' . $training->mentors->pluck('name')->implode(', ') . '). A training now has one: use Change mentor to keep one.';
        }
        if ($source === 'tick' && in_array($training->status, [TrainingStatus::IN_QUEUE, TrainingStatus::PRE_TRAINING], true)) { // it sets the waiting-list order
            $tasks[] = 'Migration: the theory was ticked as done before the Moodle link, but Moodle has no pass for this student. Check it, then keep it (Pass by override is already set) or use Back to the Theory stage.';
        }
        if ($source === null && in_array($training->status, [TrainingStatus::ACTIVE_TRAINING, TrainingStatus::AWAITING_EXAM], true)) {
            $tasks[] = 'Migration: in training with no theory on record, so the theory is set to Pass by override. Check that the student did the theory.';
        }
        if (in_array(app(VatssaDiscordGate::class)->status((int) $training->user_id), [VatssaDiscordGate::NOT_ON, VatssaDiscordGate::LEFT], true)) {
            $tasks[] = 'Migration: the student is not on the VATSSA Discord. Ask them to join, or use Waive Discord requirement.';
        }
        if ($problem = $this->typeProblem($training)) {
            $tasks[] = 'Migration: this training does not meet the training type rules (' . $problem . '). Change its type or ratings, or close it.';
        }
        $goesBackToTheory = $source === null && in_array($training->status, [TrainingStatus::IN_QUEUE, TrainingStatus::PRE_TRAINING], true);
        if ($goesBackToTheory && Endorsement::where('user_id', $training->user_id)->where('type', 'SOLO')->where('revoked', false)->where('expired', false)->exists()) {
            $tasks[] = 'Migration: back in the Theory stage, but the student still holds an active solo endorsement. Revoke it, or check the theory.';
        }

        return $tasks;
    }

    /**
     * Whether this open training breaks the training type rules of 3 Dec (who may have the type, and which
     * rating it trains). The roster and hours rules are left out: they apply when a training is created.
     */
    private function typeProblem(Training $training): ?string
    {
        $user = $training->user;
        $current = VatssaTrainingRules::current($user);
        if (in_array($current, [VatsimRating::SUS, VatsimRating::INA], true)) {
            return 'the VATSIM account is ' . ($current === VatsimRating::SUS ? 'suspended' : 'inactive');
        }
        $vatsim = $training->ratings->filter(fn ($r) => $r->vatsim_rating !== null);
        $type = (int) $training->type;
        $name = VatssaTrainingRules::TYPE_NAMES[$type] ?? null;
        if ($vatsim->isEmpty() || $name === null) {
            return null; // an endorsement training: its own rules
        }
        $member = $user->isMember();
        if (in_array($type, [VatssaTrainingRules::STANDARD, VatssaTrainingRules::FAST_TRACK, VatssaTrainingRules::REFRESH], true) && ! $member) {
            return $name . ' training is for VATSSA members';
        }
        if ($type === VatssaTrainingRules::FAMILIARISATION && $member) {
            return 'Familiarisation is for controllers from another division';
        }
        $allowed = VatssaTrainingRules::allowedRatings($type, $current);
        if ($vatsim->contains(fn ($r) => ! in_array($r->vatsim_rating, $allowed, true))) {
            return $name . ' training for a ' . $current->name . ' is for ' . ($allowed ? implode(' or ', array_map(fn ($v) => $v->name, $allowed)) : 'no rating') . ' only';
        }

        return null;
    }

    /**
     * Upstream's open tasks become requests, as they are (Daniël, 4 Dec): a rating upgrade a Rating upgrade, a
     * solo a Solo endorsement request, the rest a Task with the old text. Same creator and date. The old task is
     * declined, not completed, so nothing treats it as a finished upgrade. Returns how many.
     */
    private function moveOldTasks(bool $dryRun): int
    {
        $tasks = Task::where('status', TaskStatus::PENDING->value)->with('subjectTraining')->get()->filter(fn (Task $t) => $t->subjectTraining !== null);
        if ($dryRun) {
            return $tasks->count();
        }
        foreach ($tasks as $task) {
            $training = $task->subjectTraining;
            $name = $task->type()->getName();
            $text = trim((string) ($task->message ?: $task->type()->getText($task)));
            $type = match (true) {
                $task->type === RatingUpgrade::class => 'rating_upgrade',
                $task->type === SoloEndorsement::class => 'solo',
                default => 'other',
            };
            DB::transaction(function () use ($task, $training, $name, $text, $type) {
                VatssaRequest::create([
                    'training_id' => $training->id, 'user_id' => $training->user_id, 'type' => $type,
                    'message' => $type === 'other' ? 'Old task (' . $name . '): ' . $text : ($text !== '' ? $text : $name . ' (old task)'),
                    'rating_id' => $type === 'rating_upgrade' ? $task->subject_training_rating_id : null,
                    'created_by' => (int) ($task->creator_user_id ?? 0),
                    'created_at' => $task->created_at ?? now(),
                ]);
                $task->forceFill(['status' => TaskStatus::DECLINED, 'closed_at' => now()])->save();
                app(VatssaTheory::class)->log($training, 'Old task moved to the new requests: ' . $name . '.');
            });
        }

        return $tasks->count();
    }

    /** The priority list is in the order people joined it: when the last mentor left, else now. */
    private function mentorLeftAt(Training $training): Carbon
    {
        $at = DB::table('training_activity')->where('training_id', $training->id)->where('type', 'MENTOR')
            ->whereNull('new_data')->whereNotNull('old_data')->max('created_at');

        return $at ? Carbon::parse($at) : now();
    }
}
