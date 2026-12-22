<?php

namespace App\Services;

use App\Contracts\DivisionApiContract;
use App\Helpers\TrainingStatus;
use App\Http\Controllers\TrainingActivityController;
use App\Http\Controllers\VatssaTheoryListController;
use App\Http\Middleware\VatssaTrainingFormGuard;
use App\Jobs\VatssaTheoryJob;
use App\Models\Endorsement;
use App\Models\Rating;
use App\Models\Training;
use App\Models\TrainingActivity;
use App\Models\TrainingExamination;
use App\Models\TrainingReport;
use App\Models\User;
use App\Models\VatssaNoShow;
use App\Models\VatssaQueueDateChange;
use App\Models\VatssaRequest;
use App\Models\VatssaTrainingMeta;
use App\Notifications\TrainingCreatedNotification;
use App\Notifications\TrainingMentorNotification;
use App\Notifications\TrainingPreStatusNotification;
use App\Services\DivisionApi\Adapters\NoOpAdapter;
use App\Services\DivisionApi\Adapters\VatssaExamAdapter;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use Illuminate\Validation\ValidationException;

/**
 * VATSSA: the theory stage, wired into upstream from VatssaServiceProvider.
 * See docs-vatssa/theory-stage.md and projects/vatssa-training/CC-THEORY-PIPELINE-SPEC.md.
 */
class VatssaTheoryStage
{
    /** Discord override chosen on the staff create form, applied once the training exists. */
    public static ?array $pendingDiscordOverride = null;

    /** Set by VatssaTrainingFormGuard when staff create a training below the hour requirement. */
    public static ?array $pendingHoursOverride = null;

    public static function register(Application $app): void
    {
        TrainingActivityController::$activityTypes[VatssaTheory::ACTIVITY] = true;

        // The exam questions are answered from VATSSA's results, whatever divisionApiEnabled says.
        // Only over the no-op adapter: VATSSA never switches the VATEUD driver on.
        $app->extend(DivisionApiContract::class, fn (DivisionApiContract $inner) => $inner instanceof NoOpAdapter && ! $inner instanceof VatssaExamAdapter ? new VatssaExamAdapter($inner) : $inner);

        // Per request (and per queued job): the wait estimates are read once.
        $app->scoped(VatssaWaitEstimates::class);

        // The training's meta row as a relation, so peek() can keep it on the model for the request.
        Training::resolveRelationUsing('vatssaMeta', fn (Training $t) => $t->hasOne(VatssaTrainingMeta::class, 'training_id'));
        self::gates();
        self::trainingEvents();
        self::ratingsChange();
        self::examUpgradeRequests();
        self::mail();
        self::views();

        // ServiceProvider::callAfterResolving, which is protected: run now if already resolved.
        $schedule = function (Schedule $schedule) {
            $schedule->command('vatssa:theory-sync')->everyFifteenMinutes()->withoutOverlapping(30);
            $schedule->command('vatssa:theory-sync --retry-only')->everyFiveMinutes()->withoutOverlapping(10);
            $schedule->command('vatssa:mentor-watch')->everyFiveMinutes()->withoutOverlapping(10);
            $schedule->command('vatssa:interest-watch')->hourly()->withoutOverlapping(30);
            $schedule->command('vatssa:pause-resume')->dailyAt('00:05');
            $schedule->command('vatssa:wait-estimates')->dailyAt('03:00');
        };
        $app->afterResolving(Schedule::class, $schedule);
        if ($app->resolved(Schedule::class)) {
            $schedule($app->make(Schedule::class));
        }
    }

    /**
     * VATSSA_THEORY_STAGE: the lock, the gates, the Open order, the solo check and the Discord closure.
     */
    public static function on(): bool
    {
        return (bool) config('vatssa.theory_stage');
    }

    /**
     * The statuses staff may move a training to by hand while the stage is on (Daniël, 27 Nov).
     * In queue and Pre-training move between themselves only through theory; Pre-training goes
     * to Active training by assigning a mentor; Active never goes back (Mentor lost instead);
     * Awaiting exam needs Active first. A closed training reopens to where its theory puts it.
     *
     * @return array<int, TrainingStatus>
     */
    public static function allowedTargets(Training $training): array
    {
        $closed = TrainingStatus::CLOSED_BY_STAFF;

        return match (true) {
            $training->status === TrainingStatus::IN_QUEUE, $training->status === TrainingStatus::PRE_TRAINING => [$closed],
            // Without a mentor (priority waiting list after Mentor lost) nobody can judge exam readiness.
            $training->status === TrainingStatus::ACTIVE_TRAINING => match (true) {
                $training->mentors->isEmpty() => [$closed],
                // On leave: nothing moves on until it resumes (3 Dec).
                VatssaTrainingMeta::peek($training)->isPaused($training) => [$closed],
                self::canComplete($training, whole: true) => [TrainingStatus::COMPLETED, TrainingStatus::AWAITING_EXAM, $closed],
                default => [TrainingStatus::AWAITING_EXAM, $closed],
            },
            $training->status === TrainingStatus::AWAITING_EXAM => self::canComplete($training, whole: true)
                ? [TrainingStatus::ACTIVE_TRAINING, TrainingStatus::COMPLETED, $closed]
                : [TrainingStatus::ACTIVE_TRAINING, $closed],
            // One open training per student: no reopen while another is open (upstream refuses it too).
            $training->status->isClosed() => $training->user->hasActiveTrainings(true) ? []
                : [VatssaTrainingMeta::peek($training)->theoryDone() ? TrainingStatus::PRE_TRAINING : TrainingStatus::IN_QUEUE],
            default => [],
        };
    }

    /**
     * Run one staff or student action on a training at a time, so two people pressing at once
     * cannot both pass the same check and repeat its changes and emails. Check again inside.
     *
     * @template T
     *
     * @param  \Closure(): T  $action
     * @return T
     */
    public static function oneAtATime(int $trainingId, \Closure $action): mixed
    {
        try {
            return Cache::lock('vatssa-training-' . $trainingId, 60)->block(10, $action);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['training' => 'Someone else is changing this training. Nothing was changed; try again.']);
        }
    }

    /**
     * What a dialog on the training page was opened on: the status, mentor and pause it sends
     * back. VatssaTrainingFormGuard refuses the dialog when any of them has changed since.
     */
    public static function pageState(Training $training): string
    {
        return sha1(json_encode([$training->status->value, $training->mentors()->pluck('users.id')->map(fn ($id) => (int) $id)->sort()->values()->all(), $training->paused_at !== null]));
    }

    /**
     * A passed practical exam report is filed on this training. Completing needs one.
     */
    public static function hasPassedExam(Training $training): bool
    {
        return TrainingExamination::where('training_id', $training->id)->where('result', 'PASSED')->exists();
    }

    /**
     * Refresh, Transfer, Familiarisation and FSS finish on the mentor's OK, which the mentor records with a
     * Ready to complete request (Daniël, 2 Dec). Anything else (or one of those without that OK) needs
     * a passed exam report; completing the whole training also needs Awaiting exam. A part (one rating
     * of several) may be completed earlier.
     */
    public static function canComplete(Training $training, bool $whole): bool
    {
        // Refresh, Transfer, Familiarisation and FSS need no checkout or exam (Daniël, 4 Dec): staff complete them
        // directly, usually once the mentor says the student is ready.
        if (VatssaTrainingRules::mentorFinishes($training) && VatssaPipelines::inTraining($training) && $training->mentors->isNotEmpty()) {
            return true;
        }

        return self::hasPassedExam($training) && (! $whole || $training->status === TrainingStatus::AWAITING_EXAM);
    }

    /** The mentor has raised Ready to complete, and nobody declined it. */
    public static function mentorSaidReady(Training $training): bool
    {
        return VatssaRequest::where('training_id', $training->id)->where('type', 'complete_ok')
            ->whereIn('status', [VatssaRequest::OPEN, VatssaRequest::DONE])->exists();
    }

    /**
     * The status buttons on the training page, one per move staff may make from here (Daniël,
     * 27 Nov: no status picker). Other moves happen by themselves: theory passed moves to
     * Pre-training, assigning a mentor moves to Active training.
     *
     * @return array<int, array{to: TrainingStatus, key: string, label: string, icon: string, tone: string, text: string}>
     */
    public static function statusActions(Training $training): array
    {
        $mentorFinishes = VatssaTrainingRules::mentorFinishes($training);
        $lastResult = $mentorFinishes ? TrainingExamination::where('training_id', $training->id)->latest('id')->value('result') : null;

        return array_map(fn (TrainingStatus $to) => ['to' => $to] + match (true) {
            $mentorFinishes && $to === TrainingStatus::AWAITING_EXAM => ['key' => 'Ready', 'label' => VatssaTrainingRules::isFss($training) ? 'Arrange an Operational Training Session' : 'Arrange a checkout', 'icon' => 'fa-flag-checkered', 'tone' => 'primary',
                'text' => 'Rarely needed: this training can be completed without one. The training moves to Awaiting exam while you arrange the ' . VatssaTrainingRules::checkoutName($training) . ' with the student.'],
            $mentorFinishes && $to === TrainingStatus::ACTIVE_TRAINING => ['key' => 'Unready', 'label' => 'Back to Active training', 'icon' => 'fa-rotate-left', 'tone' => 'warning',
                'text' => 'Back to Active training with the same mentor.'],
            $mentorFinishes && $to === TrainingStatus::COMPLETED => ['key' => 'Complete', 'label' => 'Complete training', 'icon' => 'fa-check', 'tone' => 'success',
                'text' => 'No ' . VatssaTrainingRules::checkoutName($training) . ' or exam is needed for this training. '
                    . (self::mentorSaidReady($training) ? 'The mentor (' . $training->mentors->pluck('name')->implode(', ') . ') has said in CC that the student is ready.'
                        : 'The mentor has not said in CC that the student is ready; complete it once they agree.')
                    . (strtoupper((string) $lastResult) === 'FAILED' ? ' Note: the latest ' . VatssaTrainingRules::checkoutName($training) . ' report says failed.' : '')],
            $to === TrainingStatus::AWAITING_EXAM => ['key' => 'Ready', 'label' => 'Mark ready for exam', 'icon' => 'fa-flag-checkered', 'tone' => 'success',
                'text' => 'The training moves to Awaiting exam. Book the practical exam with the student.'],
            $to === TrainingStatus::ACTIVE_TRAINING => ['key' => 'Unready', 'label' => 'Mark not ready for exam', 'icon' => 'fa-rotate-left', 'tone' => 'warning',
                'text' => 'Back to Active training with the same mentor, for more sessions before the exam.'],
            $to === TrainingStatus::COMPLETED => ['key' => 'Complete', 'label' => 'Complete training', 'icon' => 'fa-check', 'tone' => 'success',
                'text' => 'The training is finished; a passed exam report is on file.'],
            $to === TrainingStatus::CLOSED_BY_STAFF => ['key' => 'Close', 'label' => 'Close training', 'icon' => 'fa-xmark', 'tone' => 'danger',
                'text' => self::closeWarning($training) . ' The training is closed and the student sees the reason.'],
            default => ['key' => 'Reopen', 'label' => 'Reopen training', 'icon' => 'fa-rotate-right', 'tone' => 'primary',
                'text' => $to === TrainingStatus::PRE_TRAINING
                    ? 'It reopens at the back of the waiting list for a mentor (queue date today); the theory is already done. The student is emailed that it was reopened and that they are on the waiting list.'
                    : 'It reopens in the Theory stage. The student is emailed that it was reopened.'],
        }, self::allowedTargets($training));
    }

    /**
     * Why a status cannot be chosen by hand, for the refusal.
     */
    /**
     * Said on every Close (Daniël, 4 Dec): closing is for a training that ended before it was finished, never for
     * one that was successful.
     */
    public static function closeWarning(Training $training): string
    {
        return 'If the training was successful or is finished, do not close it here: '
            . (VatssaTrainingRules::mentorFinishes($training) ? 'use Complete training.' : 'it is completed by filing a passed exam report.')
            . ' Closing is only for a training that ended before it was finished.';
    }

    public static function whyNot(Training $training, TrainingStatus $target): string
    {
        return match (true) {
            $target === TrainingStatus::PRE_TRAINING && $training->status === TrainingStatus::IN_QUEUE => 'Happens by itself when the theory is passed, overridden or not required.',
            $target === TrainingStatus::IN_QUEUE && $training->status === TrainingStatus::PRE_TRAINING => 'Only if the theory stops counting.',
            $target === TrainingStatus::ACTIVE_TRAINING && $training->status === TrainingStatus::PRE_TRAINING => 'Assign a mentor: the training then moves to Active training by itself.',
            $target === TrainingStatus::ACTIVE_TRAINING => 'Needs the theory done and a mentor.',
            $target === TrainingStatus::AWAITING_EXAM && $training->status === TrainingStatus::ACTIVE_TRAINING => 'Needs a mentor. Assign one first.',
            $target === TrainingStatus::AWAITING_EXAM => 'Only from Active training.',
            in_array($target, VatssaPipelines::WAITING, true) && $training->status->isInProgress() => 'An active training does not go back to the waiting list. Use Mentor lost.',
            $target === TrainingStatus::COMPLETED && VatssaTrainingRules::mentorFinishes($training) => 'Needs a mentor, in Active training or Awaiting exam, and not on leave.',
            $target === TrainingStatus::COMPLETED => 'Only from Awaiting exam, once a passed exam report is filed.',
            $training->status->isClosed() && $training->user->hasActiveTrainings(true) => 'The student already has another open training; close that one first.',
            default => 'Not from ' . $training->status->label() . '.',
        };
    }

    /**
     * VATSSA_THEORY_AUTOMATION, which needs the theory stage: enrolment, status moves, emails.
     */
    public static function automation(): bool
    {
        return self::on() && (bool) config('vatssa.theory_automation');
    }

    /**
     * A member was pseudonymised ($deleted false) or permanently deleted. Pseudonymised: their
     * Moodle link goes, and the email log keeps only subjects (no address, no text). Their trainings
     * stay, closed, so the exam results and requests stay with them, under the pseudonym. Deleted:
     * everything of theirs goes, including what belonged to their trainings (which the database
     * has already removed). Never throws.
     */
    public static function forgetMember(int $cid, bool $deleted): void
    {
        try {
            DB::table('vatssa_moodle_links')->where('user_id', $cid)->delete();
            Cache::forget('vatssa-moodle-member-' . $cid);
            if (! $deleted) {
                DB::table('vatssa_email_log')->where('user_id', $cid)->update(['to_address' => 'removed', 'body' => null]);
                // Emails to their mentors name them in the subject.
                DB::table('vatssa_email_log')->where('user_id', '!=', $cid)
                    ->whereIn('training_id', DB::table('trainings')->where('user_id', $cid)->select('id'))
                    ->update(['subject' => 'Removed: about a pseudonymised member', 'body' => null]);

                return;
            }

            DB::table('vatssa_email_log')->where('user_id', $cid)->delete();
            DB::table('vatssa_theory_results')->where('user_id', $cid)->delete();
            DB::table('vatssa_archived_exam_results')->where('user_id', $cid)->delete(); // Sourcery, PR 70
            DB::table('vatssa_requests')->where('user_id', $cid)->delete();
            DB::table('vatssa_staff_alerts')->where('message', 'like', '%(CID ' . $cid . ')%')->delete();
            $gone = fn ($q) => $q->select('id')->from('trainings');
            DB::table('vatssa_training_meta')->whereNotIn('training_id', $gone)->delete();
            DB::table('vatssa_queue_date_history')->whereNotIn('training_id', $gone)->delete();
            DB::table('vatssa_email_log')->whereNotNull('training_id')->whereNotIn('training_id', $gone)->delete();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private static function gates(): void
    {
        Gate::define('vatssaOverride', fn (User $user, Training $training) => $user->hasPermission('training.override'));
        // Linking another Moodle account puts its results on this student: admins only (Daniël, 6 Dec).
        Gate::define('vatssaMoodleLink', fn (User $user, Training $training) => $user->hasRole('admin'));
        Gate::define('vatssaQueueDate', fn (User $user, Training $training) => $user->hasPermission('training.queue.manage'));
        // With a training: only in its area (a role without an area covers them all). Daniël, 30 Nov.
        Gate::define('vatssaRequests', fn (User $user, ?Training $training = null) => $user->hasPermission('training.requests.handle', $training?->area));
        // The Theory stage list: the ATC Training Manager and admins, and Pipeline Coordinators to see it (22 Dec).
        Gate::define('vatssaTheoryList', fn (User $user) => $user->hasPermission('training.theory.manage') || $user->hasRole('pipeline-coordinator'));
        // Special requests (rating upgrades, visiting endorsements, tasks): the ATC Training Manager and admins only (4 Dec).
        Gate::define('vatssaSpecialRequests', fn (User $user, ?Training $training = null) => $user->hasPermission('training.requests.special', $training?->area));
        // Handling one request: the special ones need the permission above as well.
        Gate::define('vatssaHandleRequest', fn (User $user, VatssaRequest $request) => $request->training !== null
            && $user->hasPermission('training.requests.handle', $request->training->area)
            && (! $request->isSpecial() || $user->hasPermission('training.requests.special', $request->training->area)));

        Gate::before(function (User $user, string $ability, array $arguments) {
            // Our timeline lines hold staff reasons and request messages: the same readers as upstream's
            // internal comments. Also with the stage off, when old lines are still there.
            if ($ability === 'view' && ($arguments[0] ?? null) === TrainingActivity::class
                && ($arguments[1] ?? null) instanceof Training && ($arguments[2] ?? null) === VatssaTheory::ACTIVITY) {
                return $arguments[1]->mentors->contains($user) || $user->hasPermission('training.activities.view', $arguments[1]->area);
            }

            if (! self::on()) {
                return null;
            }

            // No training report or exam report on a training in the Theory stage: there is no mentor yet.
            if ($ability === 'create' && in_array($arguments[0] ?? null, [TrainingReport::class, TrainingExamination::class], true)
                && ($arguments[1] ?? null) instanceof Training && app(VatssaTheory::class)->inTheoryStage($arguments[1])) {
                return false;
            }

            // Upstream passes the training first (update, close) or second, after the class (edit).
            $training = collect($arguments)->first(fn ($a) => $a instanceof Training);
            if (! $training instanceof Training) {
                return null;
            }

            // A training in the theory stage: only training.theory.manage may edit its details. Since 22 Dec the
            // Pipeline Coordinators may act on it (close it, retry Moodle, comment); overrides, the Moodle link and
            // the Discord waiver keep their own gates (training.override, admin).
            if ($ability === 'edit' && app(VatssaTheory::class)->inTheoryStage($training)
                && ! $user->hasPermission('training.theory.manage')) {
                return false;
            }

            // The student may close their own training in In queue and Pre-training, never later.
            if ($ability === 'close' && $user->is($training->user)) {
                return VatssaPipelines::isWaiting($training);
            }

            return null;
        });
    }

    private static function trainingEvents(): void
    {
        // A solo issued to the student completes their open Solo endorsement request (Daniël, 2 Dec).
        Endorsement::created(function (Endorsement $endorsement) {
            if ($endorsement->type !== 'SOLO') {
                return;
            }
            foreach (VatssaRequest::open()->where('type', 'solo')->where('user_id', $endorsement->user_id)->get() as $request) {
                $request->forceFill(['status' => VatssaRequest::DONE, 'closed_by' => Auth::id(), 'closed_at' => now()])->save();
                if ($request->training) {
                    app(VatssaTheory::class)->log($request->training, 'Request done: Solo endorsement (the solo was issued).', Auth::user());
                }
            }
        });

        Training::created(function (Training $training) {
            // Only for the member it was given for: a create that failed after setting it must not pass it on (review, 10 Dec).
            if (self::$pendingDiscordOverride && (int) self::$pendingDiscordOverride['user'] !== (int) $training->user_id) {
                self::$pendingDiscordOverride = null;
            }
            if (self::$pendingDiscordOverride) {
                VatssaTrainingMeta::for($training)->forceFill([
                    'discord_override_by' => self::$pendingDiscordOverride['by'],
                    'discord_override_reason' => self::$pendingDiscordOverride['reason'],
                ])->save();
                app(VatssaTheory::class)->log($training, 'Created without Discord membership. Reason: ' . self::$pendingDiscordOverride['reason'], User::find(self::$pendingDiscordOverride['by']));
                self::$pendingDiscordOverride = null;
            }
            if (self::$pendingHoursOverride) {
                app(VatssaTheory::class)->log($training, self::$pendingHoursOverride['text'], User::find(self::$pendingHoursOverride['by']));
                self::$pendingHoursOverride = null;
            }
            // Delayed: upstream attaches the ratings just after this event.
            VatssaTheoryJob::dispatch('created', $training->id)->afterCommit()->delay(now()->addSeconds(20));
        });

        // The member's VATSIM rating changed while a training is open (Daniël, 29 Nov: do nothing to
        // the training, tell staff). Only when the new rating already covers what is being trained.
        User::updated(function (User $user) {
            if (! self::on() || ! $user->wasChanged('rating')) {
                return;
            }
            $new = VatssaTrainingRules::current($user);
            foreach ($user->trainings()->where('status', '>=', TrainingStatus::IN_QUEUE->value)->with('ratings')->get() as $training) {
                $top = $training->getHighestVatsimRating();
                // A passed exam means the upgrade is expected: staff complete the training as normal.
                if (! $top || $new->isLessThan($top->vatsim_rating) || self::hasPassedExam($training)) {
                    continue;
                }
                $text = 'Rating changed at VATSIM to ' . $new->name . ' while training for ' . $training->getInlineRatings() . '. Check whether this training should continue or close.';
                VatssaRequest::raise($training, 'other', $text, null);
                app(VatssaStaffAlerts::class)->raise('rating_changed', $user->name . ' (CID ' . $user->id . '): ' . $text . ' Training ' . $training->id . '.', ['training_id' => $training->id]);
            }
        });

        Training::updating(function (Training $training) {
            if (! self::on() || ! $training->isDirty('status')) {
                return;
            }

            $old = TrainingStatus::from((int) ($training->getRawOriginal('status')));
            $new = $training->status;
            $meta = VatssaTrainingMeta::peek($training);

            // Leaving theory (from In queue, Pre-training, or a closed status) needs theory
            // done. Active to Awaiting exam is not gated: such a training is past theory.
            $leavingTheory = in_array($old, VatssaPipelines::WAITING, true) || $old->isClosed();
            if ($leavingTheory && in_array($new, [TrainingStatus::ACTIVE_TRAINING, TrainingStatus::AWAITING_EXAM], true) && ! $meta->theoryDone()) {
                throw ValidationException::withMessages(['status' => 'The theory is not passed. Only Pass by override lets this training move on.']);
            }

            if ($old->isClosed() && $new->isOpen() && ! $meta->discord_override_by
                && in_array(app(VatssaDiscordGate::class)->status($training->user_id), [VatssaDiscordGate::LEFT, VatssaDiscordGate::NOT_ON], true)) {
                throw ValidationException::withMessages(['status' => 'This member is not on the VATSSA Discord. Reopening needs a Discord override.']);
            }
        });

        Training::updated(function (Training $training) {
            if (! self::on() || ! $training->wasChanged('status')) {
                return;
            }

            $old = $training->getOriginal('status');
            $old = $old instanceof TrainingStatus ? $old : TrainingStatus::from((int) $old);
            app(VatssaTheory::class)->detachMentorsIfInTheory($training, Auth::user());

            // A closed training keeps no mentor and is on no list. The mentor is told only when it closed
            // early: a completed training is their own work, and needs no "you are released" email.
            if ($training->status->isClosed() && $training->mentors()->exists()) {
                app(VatssaTheory::class)->removeMentors($training, $training->mentors()->get(), Auth::user(),
                    $training->status === TrainingStatus::COMPLETED ? null
                        : 'The training was closed' . ($training->closed_reason ? ': ' . $training->closed_reason : '') . '.');
            }

            // Closing it any way completes a request to close it, and ends its pause: otherwise
            // vatssa:pause-resume would later tell the student a closed training has resumed.
            if ($training->status->isClosed()) {
                VatssaRequest::open()->where('training_id', $training->id)->where('type', 'close')
                    ->update(['status' => VatssaRequest::DONE, 'closed_by' => Auth::id(), 'closed_at' => now()]);
                VatssaTrainingMeta::where('training_id', $training->id)->whereNotNull('paused_until')->update(['paused_until' => null, 'pause_reason' => null]);
            }

            if ($training->status === TrainingStatus::COMPLETED) {
                VatssaRequest::open()->where('training_id', $training->id)->where('type', 'complete_ok')
                    ->update(['status' => VatssaRequest::DONE, 'closed_by' => Auth::id(), 'closed_at' => now()]);
            }

            if ($training->status === TrainingStatus::AWAITING_EXAM) {
                VatssaRequest::open()->where('training_id', $training->id)->where('type', 'exam_ready')
                    ->update(['status' => VatssaRequest::DONE, 'closed_by' => Auth::id(), 'closed_at' => now()]);
            }

            if ($training->status === TrainingStatus::COMPLETED && (int) $training->type === VatssaTrainingRules::FAMILIARISATION) {
                VatssaRequest::raise($training, 'visiting_endorsement',
                    'Familiarisation completed for ' . $training->getInlineRatings() . '. Create the visiting endorsement.', Auth::user());
            }

            if ($old->isClosed() && $training->status->isOpen()) {
                VatssaTheoryJob::dispatch('reenrol', $training->id)->afterCommit();
                // Back of the waiting list (Daniël, 3 Dec): the queue date is the day it reopens, and the
                // old priority place does not come back. The old date stays in the history.
                $meta = VatssaTrainingMeta::where('training_id', $training->id)->first();
                if ($meta?->theoryDone()) {
                    if ($meta->queue_date && ! $meta->queue_date->isToday()) {
                        VatssaQueueDateChange::create(['training_id' => $training->id, 'old_date' => $meta->queue_date, 'new_date' => now(),
                            'reason' => 'Reopened: back of the waiting list', 'changed_by' => Auth::id()]);
                    }
                    $meta->forceFill(['queue_date' => now(), 'mentor_lost_at' => null, 'priority_reason' => null])->save();
                    $training->setRelation('vatssaMeta', $meta);
                }
                // The student is always told (Daniël, 2 Dec): reopened, then, with theory done, the waiting list.
                $mail = app(VatssaTrainingMail::class);
                $mail->send($training, 'reopened');
                if ($training->status === TrainingStatus::PRE_TRAINING) {
                    $mail->send($training, 'theory_already_passed');
                }
            }
        });
    }

    /**
     * A passed practical exam raises a Rating upgrade request on Open requests,
     * in place of upstream's task to a chosen person (the picker is hidden while the stage is on).
     */
    private static function examUpgradeRequests(): void
    {
        TrainingExamination::saved(function (TrainingExamination $exam) {
            if (! self::on() || ! ($exam->wasRecentlyCreated || $exam->wasChanged('result'))) {
                return;
            }
            $training = $exam->training;
            if (! $training) {
                return;
            }
            $result = strtoupper((string) $exam->result);
            $on = Carbon::parse($exam->examination_date)->toEuropeanDate();
            $by = $exam->examiner ?? Auth::user();
            // Every exam report raises a task (Daniël, 4 Dec).
            if ($result !== 'PASSED') {
                if ($training->status->isOpen() && in_array($result, ['FAILED', 'INCOMPLETE', 'POSTPONED'], true)) {
                    VatssaRequest::raise($training, 'exam_result', match ($result) {
                        'FAILED' => VatssaRequest::EXAM_FAILED . ' on ' . $on . '.',
                        'INCOMPLETE' => 'The practical exam on ' . $on . ' was not completed.',
                        default => 'The practical exam on ' . $on . ' was postponed.',
                    }, $by);
                }

                return;
            }
            if (VatssaTrainingRules::mentorFinishes($training)) {
                // A checkout on the rating they already hold upgrades nothing; the training can be completed.
                if ($training->status->isOpen()) {
                    VatssaRequest::raise($training, 'complete_ok', 'Passed the ' . VatssaTrainingRules::checkoutName($training) . ' on ' . $on . '. Complete the training.', $by);
                }

                return;
            }
            $rating = Rating::find(request()->input('subject_training_rating_id')) ?? $training->getHighestVatsimRating();
            $passedText = 'Passed the practical exam' . ($rating ? ' for ' . $rating->name : '') . ' on ' . Carbon::parse($exam->examination_date)->toEuropeanDate() . '.';
            VatssaRequest::raise($training, 'rating_upgrade', $passedText, $exam->examiner ?? Auth::user(), ['rating_id' => $rating?->id]);
            // And a routine one to complete the training (Daniël, 4 Dec). Completing it leaves the upgrade open.
            if ($training->status->isOpen()) {
                VatssaRequest::raise($training, 'complete_ok', $passedText . ' Complete the training.', $exam->examiner ?? Auth::user());
            }
        });
    }

    /**
     * Adds VatssaTrainingFormGuard to upstream's training forms (details, edit, create) and the
     * completion routes: status moves, one mentor, training-type rules, completion, ratings changes.
     */
    private static function ratingsChange(): void
    {
        // RouteMatched fires before the route's middleware, so the user is not known yet.
        // Add a middleware instead: middleware is gathered after this event, and runs
        // after the session and the route model binding.
        Event::listen(RouteMatched::class, function (RouteMatched $event) {
            if (! self::on() || ! in_array($event->route->getName(), ['training.update.request', 'training.update.details', 'training.store', 'training.action.complete', 'training.action.completepart'], true)) {
                return;
            }
            if (! in_array(VatssaTrainingFormGuard::class, $event->route->middleware(), true)) {
                $event->route->middleware(VatssaTrainingFormGuard::class);
            }
        });
    }

    private static function mail(): void
    {
        // Upstream's own "request received", "pre-training" and "mentor assigned" emails are replaced by
        // the theory flow's (VatssaTheory::mentorsChanged sends mentor_assigned).
        Event::listen(NotificationSending::class, function (NotificationSending $event) {
            if ($event->channel === 'mail' && VatssaTheoryStage::automation()
                && ($event->notification instanceof TrainingCreatedNotification || $event->notification instanceof TrainingPreStatusNotification
                    || $event->notification instanceof TrainingMentorNotification)) {
                return false;
            }
            VatssaEmailLogger::sending($event);
        });
        Event::listen(NotificationSent::class, [VatssaEmailLogger::class, 'sent']);
        Event::listen(MessageSending::class, [VatssaEmailLogger::class, 'replyTo']);
        Event::listen(MessageSent::class, [VatssaEmailLogger::class, 'log']);
    }

    private static function views(): void
    {
        // The training page: everything the VATSSA partials need, worked out once and shared as $vt.
        View::composer('training.show', function ($view) {
            $training = $view->getData()['training'] ?? null;
            if (! $training instanceof Training || ! Auth::check()) {
                return;
            }
            $user = Auth::user();
            $theory = app(VatssaTheory::class);
            $meta = VatssaTrainingMeta::peek($training);
            $requests = VatssaRequest::where('training_id', $training->id)->with('creator', 'closer')->latest('id')->get();
            $can = (object) [
                'update' => $user->can('update', $training),
                'edit' => $user->can('edit', [Training::class, $training]),
                'override' => $user->can('vatssaOverride', $training),
                'queue' => $user->can('vatssaQueueDate', $training),
                'requests' => $user->can('vatssaRequests', $training),
            ];
            $view->with('vt', (object) [
                'on' => self::on(),
                'meta' => $meta,
                'exams' => $theory->examsFor($training),
                'inTheory' => $theory->inTheoryStage($training),
                'theoryOpen' => $theory->theoryOpen($training),
                'paused' => $meta->isPaused($training),
                'pipeline' => VatssaPipelines::of($training),
                'requests' => $requests,
                'openRequests' => $requests->where('status', VatssaRequest::OPEN),
                'noShows' => VatssaNoShow::where('training_id', $training->id)->with('creator', 'remover')->latest('id')->get(),
                'earlierNoShows' => VatssaNoShow::whereIn('training_id', Training::where('user_id', $training->user_id)->where('id', '<>', $training->id)->pluck('id'))
                    ->with('creator', 'remover', 'training.ratings')->latest('id')->get(),
                'can' => $can,
                'barShown' => self::on() && ($can->update || $can->edit || $can->override),
            ]);
        });

        View::composer('training.index', function ($view) {
            $open = $view->getData()['openTrainings'] ?? null;
            if ($open !== null && self::on()) {
                $view->with('openTrainings', VatssaTheoryListController::orderOpen(collect($open)));
            }
        });

        // The apply page shows the average wait for a mentor, not upstream's queue estimate.
        View::composer('training.apply', function ($view) {
            $payload = $view->getData()['payload'] ?? null;
            if (! self::on() || ! is_array($payload)) {
                return;
            }
            $estimates = app(VatssaWaitEstimates::class);
            foreach ($payload as $areaId => $area) {
                $days = collect($area['data'] ?? [])->map(function ($rating) use ($estimates, $areaId) {
                    $ids = is_array($rating) ? explode('+', (string) ($rating['id'] ?? '')) : [$rating->id];

                    return collect($ids)->map(fn ($id) => $estimates->daysFor((int) $areaId, (int) $id))->filter()->max();
                })->filter()->max();
                $payload[$areaId]['waitingTime'] = $estimates->describeDays($days);
            }
            $view->with('payload', $payload);
        });
    }
}
