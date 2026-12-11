<?php

namespace App\Services;

use App\Helpers\TrainingStatus;
use App\Jobs\VatssaTheoryJob;
use App\Models\Training;
use App\Models\VatssaRequest;
use App\Models\VatssaTheoryExam;
use App\Models\VatssaTheoryResult;
use App\Models\VatssaTrainingMeta;
use App\Notifications\TrainingClosedNotification;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * VATSSA: what happens, in order, when a training is created, when its student first
 * logs into Moodle, when an attempt arrives, and when a failed sync is retried.
 * Called from VatssaTheoryJob, never inline in a request.
 */
class VatssaTheoryFlow
{
    public function __construct(
        private VatssaTheory $theory,
        private VatssaEnrolment $enrolment,
        private VatssaTrainingMail $mail,
        private VatssaMoodleClient $moodle,
        private VatssaStaffAlerts $alerts,
    ) {}

    /**
     * A new training. Always "Request received" first, then enrolled or theory already passed.
     */
    public function created(Training $training): void
    {
        $training = $training->fresh(['user', 'area', 'ratings']);
        if (! $training || ! $training->status->isOpen()) {
            return;
        }

        // With the theory stage off nothing happens, and no row is created: a row made
        // now would make vatssa:theory-backfill skip this training later.
        if (! VatssaTheoryStage::on()) {
            return;
        }

        // Upstream saves the ratings after creating the training. If this runs first:
        // without a queue worker (sync), run again once the request is done; with a
        // worker, come back shortly. Give up after ten minutes.
        if ($training->ratings->isEmpty()) {
            if ($training->created_at?->gt(now()->subMinutes(10))) {
                $this->deferCreated($training->id);
            }

            return;
        }

        // Once per training, however often the job is queued. Released on failure, so a retry runs it.
        $key = 'vatssa-theory-created-' . $training->id;
        if (! Cache::add($key, true, now()->addDays(2))) {
            return;
        }

        try {
            $this->theory->refresh($training, notify: false);

            if (! VatssaTheoryStage::automation()) {
                return;
            }

            $this->mail->send($training, 'request_received', [
                'moodle_step' => $this->hasAccount($training) === false ? VatssaMessageTemplates::MOODLE_STEP_NO_ACCOUNT : VatssaMessageTemplates::MOODLE_STEP_ACCOUNT,
            ], bccNewRequestStaff: true);

            $this->enrolAndMove($training, resetAttempts: true);
        } catch (\Throwable $e) {
            Cache::forget($key);

            throw $e;
        }
    }

    /** @var array<int, bool> Trainings already deferred in this process. */
    private static array $deferred = [];

    private function deferCreated(int $trainingId): void
    {
        if (config('queue.connections.' . config('queue.default') . '.driver') !== 'sync') {
            VatssaTheoryJob::dispatch('created', $trainingId)->delay(now()->addSeconds(30));

            return;
        }

        // Sync: a dispatch runs at once, still before the ratings exist, and would loop.
        if (isset(self::$deferred[$trainingId])) {
            return;
        }
        self::$deferred[$trainingId] = true;
        app()->terminating(function () use ($trainingId) {
            $training = Training::find($trainingId);
            if ($training && $training->ratings()->exists()) {
                app(self::class)->created($training);
            }
        });
    }

    /**
     * The student logged into Moodle (pushed by local_vatssa). Enrol their training if it is in the
     * Theory stage or on the waiting list. With the automation off, not even a row is made.
     */
    public function moodleLogin(int $cid): void
    {
        if (! VatssaTheoryStage::automation()) {
            return;
        }
        $training = Training::where('user_id', $cid)->whereIn('status', array_map(fn ($s) => $s->value, VatssaPipelines::WAITING))->latest('id')->first();
        if ($training && VatssaTrainingMeta::for($training)->needsEnrolment()) {
            $this->enrolAndMove($training, resetAttempts: true);
        }
    }

    /**
     * Retry a failed sync; alert staff once after an hour of failures.
     */
    public function retry(Training $training): void
    {
        $meta = VatssaTrainingMeta::for($training);
        if (! $training->status->isOpen() || ! $meta->needsEnrolment()) {
            return;
        }

        $this->enrolAndMove($training, resetAttempts: true);

        $meta->refresh();
        if ($meta->moodle_sync_state === 'failed' && ! $meta->moodle_alerted && $meta->moodle_sync_since?->lt(now()->subHour())) {
            $this->alerts->raise('moodle_failed', 'Moodle sync has failed for an hour: training ' . $training->id . ' (CID ' . $training->user_id . '). Last error: ' . $meta->moodle_sync_error, ['training_id' => $training->id]);
            $meta->forceFill(['moodle_alerted' => true])->save();
        }
    }

    /**
     * "Sync now", or a newly linked account: enrol (again) and read the attempts.
     */
    public function syncNow(Training $training): void
    {
        if (! VatssaTheoryStage::on() || ! $this->theory->inTheoryStage($training)) {
            return;
        }
        if (VatssaTrainingMeta::for($training)->needsEnrolment()) {
            $this->retry($training);
        } else {
            $this->enrolment->enrol($training, resetAttempts: false);
        }

        try {
            $this->pullAttempts($training);
        } catch (VatssaMoodleException $e) {
            VatssaTrainingMeta::for($training)->forceFill(['moodle_sync_state' => 'failed', 'moodle_sync_error' => mb_substr($e->getMessage(), 0, 500), 'moodle_sync_since' => now()])->save();
        }
    }

    /**
     * Read a student's attempts from Moodle. One CC holds that Moodle no longer has was removed
     * without an event (course reset, quiz deletion) and stops counting, but only when it was
     * stored before the read, a second read misses it too, and neither list is empty: an empty
     * list may be a fault, so staff are told instead.
     *
     * @throws VatssaMoodleException
     */
    public function pullAttempts(Training $training): void
    {
        $moodleUserId = $this->moodle->userIdFor($training->user_id);
        if (! $moodleUserId) {
            return;
        }

        $ids = fn (array $attempts) => collect($attempts)->pluck('attempt_id')->map(fn ($id) => (int) $id);
        foreach ($this->theory->examsFor($training) as $exam) {
            $quizId = (int) $exam->moodle_quiz_id;
            $stored = VatssaTheoryResult::where('user_id', $training->user_id)->where('moodle_quiz_id', $quizId)
                ->whereNotNull('moodle_attempt_id')->pluck('moodle_attempt_id')->map(fn ($id) => (int) $id);
            $attempts = $this->moodle->examAttempts($quizId, $moodleUserId)['attempts'];
            foreach ($attempts as $attempt) {
                $this->recordAttempt($training->user_id, $quizId, $attempt);
            }

            $missing = $stored->diff($ids($attempts));
            if ($missing->isNotEmpty() && $attempts !== []) {
                $attempts = $this->moodle->examAttempts($quizId, $moodleUserId)['attempts'];
                $missing = $missing->diff($ids($attempts));
            }
            if ($missing->isEmpty()) {
                continue;
            }
            if ($attempts === []) {
                if (Cache::add('vatssa-attempts-empty-' . $training->id . '-' . $quizId, true, now()->addDay())) {
                    $this->alerts->raise('attempts_missing', sprintf('Moodle returned no attempts at the %s exam for %s (CID %d), but CC holds %d. CC kept them. Check Moodle; delete them there one by one if they should not count. Training %d.',
                        $exam->rating->name, $training->user->name, $training->user_id, $missing->count(), $training->id), ['training_id' => $training->id]);
                }

                continue;
            }
            $missing->each(fn (int $id) => $this->recordAttempt($training->user_id, $quizId, ['attempt_id' => $id, 'deleted' => true]));
        }
    }

    /**
     * Reopened, or ratings changed: enrol again for the right courses, no attempt reset, no emails.
     */
    public function reenrol(Training $training): void
    {
        if (VatssaTheoryStage::automation()) {
            $this->enrolment->enrol($training, resetAttempts: false);
        }
    }

    /**
     * The bot reported the member left the VATSSA Discord: close their open training,
     * unless it has a Discord override. The normal closure email carries the reason.
     */
    public function discordLeft(int $cid): void
    {
        $training = Training::where('user_id', $cid)->where('status', '>=', TrainingStatus::IN_QUEUE->value)->latest('id')->first();
        if (! VatssaTheoryStage::on() || ! $training || VatssaTrainingMeta::peek($training)->discord_override_by) {
            return;
        }
        // This ran from a queue: they may be back, or on a newly linked account. Only a member still out is closed.
        $inServer = DB::table('vatssa_discord_members')->where('user_id', $cid)->value('in_server');
        if ($inServer === null || $inServer) {
            return;
        }

        $reason = 'Left the VATSSA Discord';
        // Closing releases the mentor and tells them (VatssaTheoryStage::trainingEvents).
        $this->theory->moveStatus($training, TrainingStatus::CLOSED_BY_SYSTEM, null, $reason);
        $training->user->notify(new TrainingClosedNotification($training, TrainingStatus::CLOSED_BY_SYSTEM, $reason));

        $this->alerts->raise('discord_left', sprintf('%s (CID %d) left the VATSSA Discord. Training %d closed by system.', $training->user->name, $cid, $training->id), ['training_id' => $training->id]);
    }

    /**
     * One attempt from Moodle, pushed or synced. Repeat-safe by attempt id.
     *
     * @param  array<string, mixed>  $attempt
     */
    public function recordAttempt(int $cid, int $quizId, array $attempt): ?VatssaTheoryResult
    {
        $exam = VatssaTheoryExam::where('moodle_quiz_id', $quizId)->first();
        if (! $exam) {
            return null;
        }

        $result = VatssaTheoryResult::where('moodle_attempt_id', (int) $attempt['attempt_id'])->first();
        // With the stage off, results are only stored: no row, theory state or status changes.
        $training = VatssaTheoryStage::on()
            ? Training::where('user_id', $cid)->where('status', '>=', TrainingStatus::IN_QUEUE->value)->latest('id')->first()
            : null;

        // An attempt never moves to another member (a wrong Moodle link would take someone's pass).
        if ($result && (int) $result->user_id !== $cid) {
            if (Cache::add('vatssa-attempt-owner-' . $result->id . '-' . $cid, true, now()->addDay())) {
                $this->alerts->raise('attempt_owner', sprintf('Moodle attempt %d belongs to CID %d in CC, but was now sent for CID %d. CC ignored it. Check the Moodle account links.',
                    $result->moodle_attempt_id, $result->user_id, $cid), []);
            }

            return null;
        }

        // A teacher deleted the attempt in Moodle: it no longer counts.
        if (! empty($attempt['deleted'])) {
            if ($result) {
                $result->delete();
                if ($training) {
                    $this->theory->log($training, sprintf('Exam attempt %d, %s: deleted in Moodle.', $result->attempt_number, $exam->rating->name));
                    $this->theory->refresh($training);
                }
            }

            return null;
        }

        $isNew = $result === null;
        $wasPassed = (bool) $result?->passed;
        $hadScore = $result?->score_percent !== null;
        $result ??= new VatssaTheoryResult(['moodle_attempt_id' => (int) $attempt['attempt_id']]);
        $result->fill([
            'user_id' => $cid,
            'rating_id' => $exam->rating_id,
            'moodle_quiz_id' => $quizId,
            'attempt_number' => (int) ($attempt['attempt_number'] ?? 0),
            'score_percent' => isset($attempt['score_percent']) ? (float) $attempt['score_percent'] : null,
            'passed' => (bool) ($attempt['passed'] ?? false),
            'finished_at' => isset($attempt['finished_at']) ? Carbon::parse($attempt['finished_at']) : now(),
            'source' => 'moodle',
        ]);
        try {
            $result->save();
        } catch (UniqueConstraintViolationException) {
            // A push and the sync stored it at once: the other one did, so go on from its row.
            return $this->recordAttempt($cid, $quizId, $attempt);
        }

        // New, or a manual grade or regrade that changed the result.
        $gotScore = ! $hadScore && $result->score_percent !== null; // new, or marked by hand after waiting
        if ($training && ($isNew || $wasPassed !== $result->passed || $gotScore)) {
            $this->theory->log($training, sprintf('Exam attempt %d, %s: %s%s%s.', $result->attempt_number, $exam->rating->name,
                $result->passed ? 'passed' : ($result->score_percent === null ? 'waiting for marking' : 'not passed'),
                $result->score_percent !== null ? ', ' . rtrim(rtrim(number_format($result->score_percent, 2), '0'), '.') . '%' : '',
                $isNew ? '' : ' (regraded)'));
            $this->theory->refresh($training);
            if ($gotScore) {
                $this->alertIfOutOfAttempts($training, $exam, $result);
            }
        }

        return $result;
    }

    /**
     * Every attempt used without a pass: a task on Open requests and an alert in the Discord staff
     * channel, once per exam and training (Daniël, 3 Dec). Counted from CC's own results, the same
     * way the student and the training page count them, so it does not depend on reaching Moodle.
     */
    /**
     * The Theory-stage problems staff must address, each a special task, raised once while it lasts
     * (Daniël, 4 Dec): no exam linked, the Moodle sync failing, every attempt used. Run by vatssa:theory-sync.
     */
    public function flagProblems(Training $training): void
    {
        if (! VatssaTheoryStage::on() || ! $this->theory->inTheoryStage($training)) {
            return;
        }
        $meta = VatssaTrainingMeta::peek($training);
        $exams = $this->theory->examsFor($training);
        $raise = function (string $prefix, string $text) use ($training) {
            if (! VatssaRequest::open()->where('training_id', $training->id)->where('type', 'other')->where('message', 'like', $prefix . '%')->exists()) {
                VatssaRequest::raise($training, 'other', $text, null);
            }
        };

        if ($exams->isEmpty()) {
            $raise('No theory exam is linked', 'No theory exam is linked to the ratings of this training. Link one on Admin, Theory exams, or use Pass by override.');
        }
        if ($meta->moodle_sync_state === 'failed') {
            $raise('The Moodle sync is failing', 'The Moodle sync is failing for this student' . ($meta->moodle_sync_error ? ': ' . mb_substr($meta->moodle_sync_error, 0, 200) : '')
                . '. Check their Moodle account, then use Sync Moodle now, or Link a Moodle account if the username is not the CID.');
        }
        foreach ($exams as $exam) {
            $results = VatssaTheoryResult::where('user_id', $training->user_id)->where('rating_id', $exam->rating_id)->get();
            $allowed = (int) config('vatssa.moodle.attempts_per_training', 3) + (int) $meta->attempts_granted;
            $failed = $results->where('source', 'moodle')->where('passed', false)->whereNotNull('score_percent')->count();
            if (! $results->contains('passed', true) && $failed >= $allowed) {
                // The same text as when the last attempt comes in, so it is never raised twice.
                $raise(sprintf('All %d attempts at the %s theory exam', $allowed, $exam->rating->name),
                    sprintf('All %d attempts at the %s theory exam used without a pass. Grant extra attempts, or close the training.', $allowed, $exam->rating->name));
            }
        }
    }

    private function alertIfOutOfAttempts(Training $training, VatssaTheoryExam $exam, VatssaTheoryResult $result): void
    {
        if ($result->passed || ! VatssaTheoryStage::on() || ! $this->theory->inTheoryStage($training)) {
            return;
        }
        $results = VatssaTheoryResult::where('user_id', $training->user_id)->where('rating_id', $exam->rating_id)->get();
        $allowed = (int) config('vatssa.moodle.attempts_per_training', 3) + (int) VatssaTrainingMeta::for($training)->attempts_granted;
        $failed = $results->where('source', 'moodle')->where('passed', false)->whereNotNull('score_percent')->count();
        if ($results->contains('passed', true) || $failed < $allowed) {
            return;
        }

        $text = sprintf('All %d attempts at the %s theory exam used without a pass. Grant extra attempts, or close the training.', $allowed, $exam->rating->name);
        if (VatssaRequest::open()->where('training_id', $training->id)->where('type', 'other')->where('message', $text)->exists()) {
            return; // already raised for this exam and this many attempts
        }
        VatssaRequest::raise($training, 'other', $text, null);
        $this->alerts->raise('attempts_used', sprintf('%s (CID %d) has used all %d attempts at the %s exam without passing. Training %d.',
            $training->user->name, $training->user_id, $allowed, $exam->rating->name, $training->id), ['training_id' => $training->id]);
    }

    /**
     * Enrol and send the right email. The status is not touched here.
     */
    private function enrolAndMove(Training $training, bool $resetAttempts): void
    {
        // One at a time per training: the 5- and 15-minute syncs and a login push can meet.
        Cache::lock('vatssa-theory-enrol-' . $training->id, 120)->get(function () use ($training, $resetAttempts) {
            $meta = VatssaTrainingMeta::for($training)->refresh();
            if (! $meta->needsEnrolment()) {
                return;
            }
            // Brought across by vatssa:theory-backfill, or enrolled and emailed before: tell nobody.
            $silent = $meta->enrolled || $meta->theory_state_reason === VatssaTrainingMeta::BACKFILLED;

            $outcome = $this->enrolment->enrol($training, $resetAttempts);
            if (! in_array($outcome, [VatssaEnrolment::ENROLLED, VatssaEnrolment::SKIPPED], true)) {
                return;
            }

            // The training stays In queue while on theory; passing moves it to Pre-training (VatssaTheory::setState).
            // Sent once: enrol() has now set `enrolled`, so a later run is silent.
            if ($silent || $outcome === VatssaEnrolment::SKIPPED) {
                return;
            }
            $training = $training->fresh(['user', 'area', 'ratings']);
            $done = VatssaTrainingMeta::for($training)->theoryDone();
            // Every type but Standard may go straight to the exam (the override group opens it).
            $this->mail->send($training, match (true) {
                $done => 'theory_already_passed',
                (int) $training->type !== VatssaTrainingRules::STANDARD => 'enrolled_direct',
                default => 'enrolled',
            });
        });
    }

    /**
     * True, false, or null when Moodle cannot be asked.
     */
    private function hasAccount(Training $training): ?bool
    {
        if (VatssaTrainingMeta::for($training)->moodle_override_by) {
            return true;
        }

        try {
            return $this->moodle->userIdFor($training->user_id) !== null;
        } catch (VatssaMoodleException) {
            return null;
        }
    }
}
