<?php

namespace App\Http\Controllers;

use App\Helpers\InterestStatus;
use App\Helpers\LogName;
use App\Helpers\TrainingStatus;
use App\Jobs\VatssaTheoryJob;
use App\Models\Training;
use App\Models\TrainingInterest;
use App\Models\User;
use App\Models\VatssaTheoryExam;
use App\Models\VatssaTrainingMeta;
use App\Notifications\TrainingInterestNotification;
use App\Services\ActivityLogService;
use App\Services\VatssaEnrolment;
use App\Services\VatssaMoodleClient;
use App\Services\VatssaMoodleException;
use App\Services\VatssaPipelines;
use App\Services\VatssaTheory;
use App\Services\VatssaTheoryStage;
use App\Services\VatssaTrainingMail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * VATSSA: the exceptions on a training's theory, for the ATC Training Manager and admins.
 *
 * Not passed and Passed are never set here: only exam results set them. Every action
 * needs a reason and is written to the training's timeline.
 */
class VatssaTheoryController extends Controller
{
    public function __construct(private VatssaTheory $theory) {}

    /**
     * The hand-set theory mark, only while the theory stage is off. The form sends the state it
     * wants, not "flip it", so a double click or an old page cannot undo someone else's change.
     */
    public function mark(Request $request, Training $training): RedirectResponse
    {
        $this->authorize('toggleTheoryCompleted', $training);

        $newState = (bool) $request->validate(['completed' => 'required|boolean'])['completed'];
        $label = $newState ? 'completed' : 'not completed';

        // Locked, so two staff pressing at once make one timeline entry.
        $changed = DB::transaction(function () use ($training, $newState, $label) {
            $locked = Training::whereKey($training->id)->lockForUpdate()->firstOrFail();
            $oldState = (bool) $locked->theory_completed;
            if ($newState === $oldState) {
                return false;
            }
            $locked->theory_completed = $newState;
            $locked->save();
            // A row made earlier must not bring back the old answer when the stage is turned on.
            VatssaTrainingMeta::whereKey($training->id)->update([
                'theory_state' => $newState ? VatssaTrainingMeta::OVERRIDDEN : VatssaTrainingMeta::NOT_PASSED,
                'override_scope' => $newState ? 'training' : null,
            ]);

            ActivityLogService::warning(LogName::Training, 'Theory marked as ' . $label . ' on training ' . $training->id);
            TrainingActivityController::create($training->id, 'THEORY', (int) $newState, (int) $oldState, Auth::id());

            return true;
        });

        return redirect($training->path())->withSuccess($changed ? 'Theory marked as ' . $label : 'Theory was already marked as ' . $label);
    }

    /**
     * Overridden (this training or permanent), Not required, or remove the manual state.
     */
    public function state(Request $request, Training $training): RedirectResponse
    {
        $this->authorize('vatssaOverride', $training);

        // One at a time per training, so a double click cannot send its emails twice.
        return VatssaTheoryStage::oneAtATime($training->id, fn () => $this->stateNow($request, $training->fresh()));
    }

    private function stateNow(Request $request, Training $training): RedirectResponse
    {
        if (! VatssaTheoryStage::on()) {
            return back()->withErrors('The theory stage is off. Nothing was changed.');
        }
        $clearing = $request->input('state') === 'clear';
        if ($clearing ? ! $this->theory->canReturnToTheory($training) : ! $this->theory->theoryOpen($training)) {
            return back()->withErrors($clearing
                ? 'Only a training on the waiting list or the priority list, without a mentor, goes back to the Theory stage.'
                : 'The theory is settled once a training has a mentor; it can no longer be changed.');
        }
        $data = $request->validate([
            'state' => 'required|in:overridden,clear', // Not required is no longer offered (4 Dec): Pass by override instead
            'scope' => 'nullable|in:training,permanent', // ignored: always permanent
            'reason' => 'required_unless:state,clear|nullable|string|min:3|max:500',
        ]);

        if ($data['state'] === 'clear') {
            $this->theory->clearManual($training, Auth::user());

            return back()->withSuccess('Theory override removed.');
        }

        // An override is always a permanent pass of that rating (Daniël, 2 Dec); the scope is no longer chosen.
        $this->theory->setManual($training, $data['state'], 'permanent', $data['reason'], Auth::user());
        ActivityLogService::warning(LogName::Training, 'Theory set to ' . $data['state'] . ' on training ' . $training->id);

        return back()->withSuccess(VatssaTrainingMeta::label($data['state']) . '.');
    }

    /** Take back every extra attempt granted on this training (4 Dec: every override can be undone). */
    public function revokeAttempts(Training $training, VatssaEnrolment $enrolment): RedirectResponse
    {
        $this->authorize('vatssaOverride', $training);
        $meta = VatssaTrainingMeta::for($training);
        if ((int) $meta->attempts_granted === 0) {
            return back()->withErrors('No extra attempts were granted on this training.');
        }
        try {
            foreach ($this->theory->examsFor($training) as $exam) {
                $enrolment->revokeAttempts($training, $exam);
            }
        } catch (VatssaMoodleException $e) {
            return back()->withErrors('Moodle did not take it: ' . $e->getMessage());
        }
        $granted = (int) $meta->attempts_granted;
        $meta->forceFill(['attempts_granted' => 0])->save();
        $this->theory->log($training, sprintf('Extra attempts taken back (%d). Attempts already used stay counted.', $granted), Auth::user());

        return back()->withSuccess('Extra attempts taken back.');
    }

    public function grantAttempts(Request $request, Training $training, VatssaEnrolment $enrolment, VatssaTrainingMail $mail): RedirectResponse
    {
        $this->authorize('vatssaOverride', $training);
        if (! $this->theory->inTheoryStage($training)) {
            return back()->withErrors('Only for a training in the Theory stage.');
        }
        $data = $request->validate([
            'rating_id' => 'required|integer',
            'count' => 'required|integer|min:1|max:10',
            'reason' => 'required|string|min:3|max:500',
        ]);

        $exam = VatssaTheoryExam::where('rating_id', $data['rating_id'])->firstOrFail();
        abort_unless($training->ratings->contains('id', $exam->rating_id), 422, 'That exam is not part of this training.');

        try {
            $enrolment->grantAttempts($training, $exam, (int) $data['count']);
        } catch (VatssaMoodleException $e) {
            return back()->withErrors('Moodle did not take it: ' . $e->getMessage());
        }

        $this->theory->log($training, sprintf('%d more attempt(s) granted at the %s exam. Reason: %s', $data['count'], $exam->rating->name, $data['reason']), Auth::user());
        $mail->send($training, 'attempts_granted', ['attempts' => (string) $data['count'], 'exam' => $exam->rating->name]);

        return back()->withSuccess($data['count'] . ' more attempt(s) granted.');
    }

    /**
     * Skip the Discord requirement for this training. (The Moodle waiver was removed on 3 Dec: staff
     * use Pass by override or Not required instead.)
     */
    public function requirementOverride(Request $request, Training $training): RedirectResponse
    {
        $this->authorize('vatssaOverride', $training);
        // Every override can be undone (Daniël, 4 Dec).
        if ($request->boolean('undo')) {
            $request->validate(['what' => 'required|in:discord']);
            $meta = VatssaTrainingMeta::for($training);
            if (! $meta->discord_override_by) {
                return back()->withErrors('There is no Discord waiver on this training.');
            }
            $meta->forceFill(['discord_override_by' => null, 'discord_override_reason' => null])->save();
            $this->theory->log($training, 'Discord waiver removed: the student must be on the VATSSA Discord again.', Auth::user());

            return back()->withSuccess('Discord waiver removed.');
        }
        $data = $request->validate(['what' => 'required|in:discord', 'reason' => 'required|string|min:3|max:500']);

        $meta = VatssaTrainingMeta::for($training);
        $meta->forceFill([$data['what'] . '_override_by' => Auth::id(), $data['what'] . '_override_reason' => $data['reason']])->save();
        $this->theory->log($training, ucfirst($data['what']) . ' requirement overridden. Reason: ' . $data['reason'], Auth::user());

        return back()->withSuccess(ucfirst($data['what']) . ' requirement overridden.');
    }

    /**
     * For a Moodle account whose username is not the CID.
     */
    public function linkMoodle(Request $request, Training $training, VatssaMoodleClient $moodle): RedirectResponse
    {
        $this->authorize('vatssaMoodleLink', $training);
        if (! $this->theory->inTheoryStage($training)) {
            return back()->withErrors('Only for a training in the Theory stage.');
        }
        $data = $request->validate(['moodle_user_id' => 'required|integer|min:1']);

        // The account must not be someone else's: its results would count for this student.
        if (DB::table('vatssa_moodle_links')->where('moodle_user_id', $data['moodle_user_id'])->where('user_id', '!=', $training->user_id)->exists()) {
            return back()->withErrors('That Moodle account is already linked to another member. Nothing was changed.');
        }
        try {
            $username = $moodle->usernameOf((int) $data['moodle_user_id']);
        } catch (VatssaMoodleException $e) {
            return back()->withErrors('The account could not be checked, so nothing was changed. ' . $e->getMessage());
        }
        if ($username === null) {
            return back()->withErrors('Moodle has no account with that id. Nothing was changed.');
        }
        if (ctype_digit($username) && (int) $username !== (int) $training->user_id && User::whereKey((int) $username)->exists()) {
            return back()->withErrors('That Moodle account belongs to another member. Nothing was changed.');
        }

        // A different account has to be enrolled, and get its attempts, from the start.
        $linked = DB::table('vatssa_moodle_links')->where('user_id', $training->user_id)->value('moodle_user_id');
        if ((int) $linked !== (int) $data['moodle_user_id']) {
            VatssaTrainingMeta::for($training)->forceFill(['enrolled' => false, 'attempts_reset' => false, 'moodle_sync_state' => 'pending'])->save();
            Cache::forget('vatssa-moodle-member-' . $training->user_id);
        }

        DB::table('vatssa_moodle_links')->updateOrInsert(
            ['user_id' => $training->user_id],
            ['moodle_user_id' => $data['moodle_user_id'], 'linked_by' => Auth::id(), 'updated_at' => now(), 'created_at' => now()],
        );
        $this->theory->log($training, 'Moodle account ' . $data['moodle_user_id'] . ' linked by hand.', Auth::user());
        VatssaTheoryJob::dispatch('sync', $training->id);

        return back()->withSuccess('Moodle account linked. Enrolment queued.');
    }

    /**
     * Move a training in the waiting list. "before" puts it just ahead of another waiting
     * training, "end" puts it last, "date" sets a queue date by hand. Every change is kept.
     */
    public function queueDate(Request $request, Training $training): RedirectResponse
    {
        $this->authorize('vatssaQueueDate', $training);

        // One at a time per training, so a double click cannot send its emails twice.
        return VatssaTheoryStage::oneAtATime($training->id, fn () => $this->queueDateNow($request, $training->fresh()));
    }

    private function queueDateNow(Request $request, Training $training): RedirectResponse
    {
        $data = $request->validate([
            'mode' => 'nullable|in:before,end,date',
            'before' => 'required_if:mode,before|nullable|integer|exists:trainings,id',
            'date' => 'required_if:mode,date|nullable|date_format:Y-m-d|before_or_equal:today',
            'reason' => 'required|string|min:3|max:500',
        ]);

        if (VatssaPipelines::position($training) === null) {
            return back()->withErrors('This training is not on the waiting list. Nothing was changed.');
        }

        $mode = $data['mode'] ?? 'date';
        if ($mode === 'before') {
            $target = Training::findOrFail($data['before']);
            abort_if($target->id === $training->id, 422);
            if (VatssaPipelines::position($target) === null || VatssaPipelines::of($target) !== VatssaPipelines::of($training)) {
                return back()->withErrors('That student is no longer on this waiting list. Nothing was changed.');
            }
            $targetDate = VatssaTrainingMeta::peek($target)->queue_date ?? $target->created_at;
            $date = $targetDate->copy()->subSecond();
        } elseif ($mode === 'end') {
            $date = now();
        } else {
            $date = Carbon::createFromFormat('Y-m-d', $data['date'])->startOfDay();
        }

        $this->theory->setQueueDate($training, $date, $data['reason'], Auth::user());

        return back()->withSuccess('Waiting list updated.');
    }

    /**
     * Remove a training's mentor. In Active training with no mentor left, the training goes
     * straight to "Needs a new mentor" (it does not wait for vatssa:mentor-watch).
     */
    public function mentorLost(Request $request, Training $training): RedirectResponse
    {
        $this->authorize('update', $training);

        // One at a time per training, so a double click cannot send its emails twice.
        return VatssaTheoryStage::oneAtATime($training->id, fn () => $this->mentorLostNow($request, $training->fresh()));
    }

    private function mentorLostNow(Request $request, Training $training): RedirectResponse
    {
        $data = $request->validate([
            'mentors' => 'required|array|min:1',
            'mentors.*' => 'integer',
            'reason' => 'required|in:left,stepped_down,student_asked,other',
            'note' => 'required_if:reason,other|nullable|string|max:300',
        ]);
        $reasons = ['left' => 'Mentor left the training team', 'stepped_down' => 'Mentor stepped down from this student',
            'student_asked' => 'Student asked for a new mentor', 'other' => 'Other'];

        $removed = $training->mentors->whereIn('id', $data['mentors']);
        if ($removed->isEmpty()) { // sent twice, or from a page opened before the mentor changed
            return back()->withErrors('That mentor is no longer on this training. Nothing was changed.');
        }
        $before = $training->mentors->pluck('id')->all();
        $this->theory->removeMentors($training, $removed, Auth::user(), $reasons[$data['reason']] . (! empty($data['note']) ? ' (' . $data['note'] . ')' : ''));
        $this->theory->mentorsChanged($training, Auth::user(), $before);
        if (VatssaTrainingMeta::peek($training)->mentor_lost_at !== null) {
            app(VatssaTrainingMail::class)->send($training, 'mentor_changed');
        } elseif (VatssaTrainingMeta::peek($training)->isPaused($training) && $training->status === TrainingStatus::ACTIVE_TRAINING) {
            app(VatssaTrainingMail::class)->send($training, 'mentor_changed_paused',
                VatssaTrainingMeta::peek($training)->paused_until ? [] : ['pause_until' => 'further notice']);
        }

        $lost = VatssaTrainingMeta::peek($training)->mentor_lost_at !== null;
        $this->theory->log($training, 'Mentor removed: ' . $removed->pluck('name')->implode(', ') . '. Reason: ' . $reasons[$data['reason']]
            . (! empty($data['note']) ? ' (' . $data['note'] . ')' : '') . '.' . ($lost ? ' Now on Needs a new mentor.' : ''), Auth::user());

        return back()->withSuccess($lost ? 'Mentor removed. The training is now on Needs a new mentor.' : 'Mentor removed.');
    }

    /**
     * Ask a student with a mentor whether they still want the training: upstream's interest
     * email. Not answered by the deadline, the training closes (vatssa:interest-watch).
     */
    public function checkInterest(Training $training): RedirectResponse
    {
        $this->authorize('update', $training);

        return VatssaTheoryStage::oneAtATime($training->id, fn () => $this->checkInterestNow($training->fresh()));
    }

    private function checkInterestNow(Training $training): RedirectResponse
    {
        if ($error = self::startActivityCheck($training, Auth::user())) {
            return back()->withErrors($error);
        }
        $deadline = TrainingInterest::where('training_id', $training->id)->latest('id')->value('deadline');

        return back()->withSuccess('Activity check sent. Not answered by ' . \Illuminate\Support\Carbon::parse($deadline)->toEuropeanDate() . ', the training closes.');
    }

    /**
     * Send the activity check (the interest email, 14 days to answer). Also used by the Student not
     * responding request. Null when sent; the reason when not.
     */
    public static function startActivityCheck(Training $training, ?\App\Models\User $by): ?string
    {
        if (! VatssaPipelines::inTraining($training) || ! $training->mentors()->exists()) {
            return 'An activity check needs a training in progress with a mentor. Nothing was sent.';
        }
        if (VatssaTrainingMeta::peek($training)->isPaused($training)) {
            return 'The training is paused. Check activity once it resumes.';
        }
        if (TrainingInterest::where('training_id', $training->id)->whereNull('confirmed_at')->where('expired', InterestStatus::NOT_EXPIRED)
            ->where('deadline', '>', now())->exists()) {
            return 'An activity check is already waiting for the student\'s answer.';
        }

        $interest = TrainingInterest::create([
            'training_id' => $training->id,
            'key' => sha1($training->id . now()->format('Ymd_His') . random_int(0, 9999)),
            'deadline' => now()->addDays(14),
        ]);
        self::sendActivityCheck($training, $interest);
        app(VatssaTheory::class)->log($training, 'Activity check sent (interest email); answer needed by ' . $interest->deadline->toEuropeanDate() . '.', $by);

        return null;
    }

    /**
     * The activity check email for a training with a mentor: VATSSA's template with a Confirm button
     * once the automation is on (Daniël, 2 Dec), upstream's interest email before that.
     */
    public static function sendActivityCheck(Training $training, TrainingInterest $interest, bool $reminder = false): void
    {
        if (! VatssaTheoryStage::automation()) {
            $training->user->notify(new TrainingInterestNotification($training, $interest, $reminder));

            return;
        }
        app(VatssaTrainingMail::class)->send($training, 'activity_check', ['deadline' => $interest->deadline->toEuropeanDate()],
            button: [route('training.confirm.interest', ['training' => $training->id, 'key' => $interest->key]), 'Yes, I want to continue']);
    }

    /**
     * The ATC Training Manager moves a waiting-list training onto the priority list, or off it.
     */
    public function priority(Request $request, Training $training): RedirectResponse
    {
        $this->authorize('vatssaQueueDate', $training);

        // One at a time per training, so a double click cannot send its emails twice.
        return VatssaTheoryStage::oneAtATime($training->id, fn () => $this->priorityNow($request, $training->fresh()));
    }

    private function priorityNow(Request $request, Training $training): RedirectResponse
    {
        $data = $request->validate(['action' => 'required|in:add,remove', 'reason' => 'required_if:action,add|nullable|string|min:3|max:300']);
        if ($data['action'] === 'add') {
            if ($training->status !== TrainingStatus::PRE_TRAINING) {
                return back()->withErrors('Only a training on the waiting list can be moved to the priority list. Nothing was changed.');
            }
            $this->theory->setPriority($training, $data['reason'], Auth::user());

            return back()->withSuccess('Moved to the priority list.');
        }
        if ($training->status !== TrainingStatus::PRE_TRAINING || ! VatssaPipelines::isPriority($training)) {
            return back()->withErrors('Only a waiting-list training on the priority list can go back to the waiting list. Nothing was changed.');
        }
        $this->theory->setPriority($training, null, Auth::user());

        return back()->withSuccess('Taken off the priority list.');
    }

    public function retry(Training $training): RedirectResponse
    {
        $this->authorize('update', $training);
        if (! $this->theory->inTheoryStage($training)) {
            return back()->withErrors('Only for a training in the Theory stage.');
        }
        VatssaTheoryJob::dispatch('sync', $training->id);

        return back()->withSuccess('Moodle sync queued.');
    }
}
