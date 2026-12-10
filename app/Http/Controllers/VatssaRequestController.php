<?php

namespace App\Http\Controllers;

use App\Helpers\TaskStatus;
use App\Helpers\TrainingStatus;
use App\Models\Endorsement;
use App\Models\Task;
use App\Models\Training;
use App\Models\VatssaRequest;
use App\Services\TrainingService;
use App\Services\VatssaNoShows;
use App\Services\VatssaPause;
use App\Services\VatssaPipelines;
use App\Services\VatssaTheory;
use App\Services\VatssaTheoryStage;
use App\Services\VatssaTrainingRules;
use App\Tasks\Types\RatingUpgrade;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * VATSSA: mentor requests, in place of upstream's "send a task to a person". A training's
 * mentors raise them (the student asks only for leave or to close it); every Pipeline
 * Coordinator, ATM and admin sees the board, split by pipeline, and anyone of them
 * completes or declines. Every step is written to the training's timeline.
 */
class VatssaRequestController extends Controller
{
    public function __construct(private VatssaTheory $theory) {}

    /**
     * The Tasks page (3 Dec): every open request and task the viewer can handle, on any training, oldest first.
     */
    public function index(): View
    {
        abort_unless(Auth::user()->can('vatssaSpecialRequests'), 403);
        $requests = VatssaRequest::open()->with(['training.ratings', 'training.area', 'training.mentors', 'student', 'creator'])->orderBy('created_at')->get()
            ->filter(fn (VatssaRequest $r) => $r->training && $r->isSpecial() && Auth::user()->can('vatssaSpecialRequests', $r->training))->values();
        $legacy = Task::where('status', TaskStatus::PENDING->value)->with('assignee', 'subjectTraining.user', 'subjectTraining.area')->get()
            ->filter(fn (Task $t) => $t->subjectTraining && Auth::user()->can('vatssaRequests', $t->subjectTraining));
        $counts = $requests->countBy(fn (VatssaRequest $r) => VatssaPipelines::of($r->training))->all();

        return view('vatssa.requests.index', compact('requests', 'legacy', 'counts'));
    }

    public function store(Request $request, Training $training): RedirectResponse
    {
        return VatssaTheoryStage::oneAtATime($training->id, fn () => $this->storeNow($request, $training->fresh()));
    }

    private function storeNow(Request $request, Training $training): RedirectResponse
    {
        $data = $request->validate([
            'type' => 'required|string',
            'message' => 'required|string|min:3|max:1000',
            'until' => 'required_if:type,loa|nullable|date_format:Y-m-d|after:today',
            'release_mentor' => 'nullable|in:keep,release',
        ]);
        abort_unless(in_array($data['type'], VatssaRequest::raisableTypes($training, Auth::user()), true), 403);

        // On leave, the mentor who asks decides whether they stay; a request from the student or staff leaves it to whoever pauses.
        $mentorChoice = $data['type'] === 'loa' && $training->mentors->contains(Auth::user()) && isset($data['release_mentor'])
            ? $data['release_mentor'] === 'release' : null;
        $raised = VatssaRequest::raise($training, $data['type'], $data['message'], Auth::user(),
            $data['type'] === 'loa' ? ['until' => $data['until'], 'release_mentor' => $mentorChoice] : []);
        if (! $raised) {
            throw ValidationException::withMessages(['type' => 'There is already an open ' . VatssaRequest::labelFor($data['type'], $training) . ' request for this training.']);
        }

        return back()->withSuccess('Request sent to the training staff.');
    }

    public function complete(VatssaRequest $vatssaRequest, VatssaPause $pause): RedirectResponse
    {
        $this->authorize('vatssaRequests', $vatssaRequest->training()->firstOrFail());
        // A special request needs the ATM or an admin (4 Dec); one already handled gets its own message below.
        if ($vatssaRequest->status === VatssaRequest::OPEN) {
            $this->authorize('vatssaHandleRequest', $vatssaRequest);
        }

        return VatssaTheoryStage::oneAtATime($vatssaRequest->training_id, fn () => $this->completeNow($vatssaRequest->fresh(), $pause));
    }

    private function completeNow(VatssaRequest $vatssaRequest, VatssaPause $pause): RedirectResponse
    {
        $req = $this->open($vatssaRequest);
        $training = $req->training;

        // A solo request is done only when the solo really exists (Daniël, 2 Dec): it closes by itself.
        if ($req->type === 'solo') {
            return back()->withErrors('This request closes by itself once the solo endorsement is issued. Press Grant solo, or decline it.');
        }
        // A visitor cannot control without the endorsement, and a coordinator cannot create one (Daniël, 2 Dec).
        if ($req->type === 'visiting_endorsement') {
            if (Auth::user()->cannot('create', [Endorsement::class, 'VISITING'])) {
                return back()->withErrors('Only staff who can grant visiting endorsements can mark this done. Membership checks the visitor\'s history first, then the ATC Training Manager creates it.');
            }
            if (VatssaTrainingRules::visitingCovers($training->user) === null) {
                return back()->withErrors('The student has no visiting endorsement in CC yet. Create it on the Endorsements page first: without it the visitor cannot control.');
            }
        }
        if ($req->type === 'complete_ok') {
            if (Auth::user()->cannot('update', $training) || ! VatssaTheoryStage::canComplete($training, whole: true)) {
                return back()->withErrors('This training cannot be completed now. ' . VatssaTheoryStage::whyNot($training, TrainingStatus::COMPLETED));
            }
            if ($error = app(TrainingService::class)->completeWholeTraining($training)) {
                return back()->withErrors($error);
            }
        }

        // Done on a No-show request counts it (Daniël, 6 Dec); declining it means it was not a no-show.
        if ($req->type === 'no_show') {
            if (Auth::user()->cannot('update', $training)) {
                return back()->withErrors('Only staff who manage this training can count a no-show.');
            }
            if (! $training->status->isOpen()) {
                return back()->withErrors('The training is closed, so no no-show is recorded. Decline the request instead.');
            }
            app(VatssaNoShows::class)->add($training, null, $req->message, Auth::user(), $req->id);
        }
        if ($req->type === 'not_responding') {
            if (Auth::user()->cannot('update', $training)) {
                return back()->withErrors('Only staff who manage this training can send the activity check.');
            }
            if ($error = VatssaTheoryController::startActivityCheck($training, Auth::user())) {
                return back()->withErrors($error);
            }
        }
        if ($req->type === 'exam_result' && str_starts_with((string) $req->message, VatssaRequest::EXAM_FAILED)
            && $training->status === TrainingStatus::AWAITING_EXAM) {
            if (Auth::user()->cannot('update', $training)) {
                return back()->withErrors('Only staff who manage this training can move it back to Active training.');
            }
            $this->theory->moveStatus($training, TrainingStatus::ACTIVE_TRAINING, Auth::user());
        }
        if ($req->type === 'exam_ready') {
            if (! in_array(TrainingStatus::AWAITING_EXAM, VatssaTheoryStage::allowedTargets($training), true)) {
                return back()->withErrors('The training is no longer in Active training with a mentor. Decline the request instead.');
            }
            $this->theory->moveStatus($training, TrainingStatus::AWAITING_EXAM, Auth::user());
        }
        if ($req->type === 'close') {
            if (Auth::user()->cannot('update', $training)) {
                return back()->withErrors('You cannot close this training. In the Theory stage only the ATC Training Manager or an admin can.');
            }
            if (! in_array(TrainingStatus::CLOSED_BY_STAFF, VatssaTheoryStage::allowedTargets($training), true)) {
                return back()->withErrors('The training cannot be closed from ' . $training->status->label() . '.');
            }
            // The student sees this reason, never the request's own message.
            $reason = request()->validate(['closed_reason' => 'required|string|min:3|max:65'])['closed_reason'];
            $this->theory->moveStatus($training, TrainingStatus::CLOSED_BY_STAFF, Auth::user(), $reason);
            app(TrainingService::class)->closeTraining($training);
        }
        if ($req->type === 'rating_upgrade') {
            // Upstream's own path, so the roster sync and the partial-completion warning still see
            // a completed RatingUpgrade task.
            $task = Task::create([
                'type' => RatingUpgrade::class,
                'subject_user_id' => $training->user_id,
                'subject_training_id' => $training->id,
                'subject_training_rating_id' => $req->rating_id,
                'assignee_user_id' => Auth::id(),
                'creator_user_id' => $req->created_by,
                'created_at' => now(),
            ]);
            $error = $task->type()->complete($task);
            if (is_string($error) && $error !== '') {
                $task->delete();

                return back()->withErrors($error);
            }
            $task->forceFill(['status' => TaskStatus::COMPLETED, 'closed_at' => now()])->save();
            $req->task_id = $task->id;
        }
        if ($req->type === 'loa') {
            if ($req->until === null || $req->until->isPast()) {
                return back()->withErrors('The end date has passed. Decline the request instead.');
            }
            if ($why = $pause->whyNot($training)) {
                return back()->withErrors($why);
            }
            $release = $req->mentorChoice() ?? request()->input('release_mentor') === 'release';
            $pause->pause($training, Carbon::parse($req->until)->startOfDay(), $req->message, Auth::user(), $release);
        }

        $req->forceFill(['status' => VatssaRequest::DONE, 'closed_by' => Auth::id(), 'closed_at' => now()])->save();
        $this->theory->log($training, 'Request done: ' . $req->label() . '.', Auth::user());

        return back()->withSuccess($req->label() . ' marked done.');
    }

    public function decline(Request $request, VatssaRequest $vatssaRequest): RedirectResponse
    {
        $this->authorize('vatssaRequests', $vatssaRequest->training()->firstOrFail());
        // A special request needs the ATM or an admin (4 Dec); one already handled gets its own message below.
        if ($vatssaRequest->status === VatssaRequest::OPEN) {
            $this->authorize('vatssaHandleRequest', $vatssaRequest);
        }

        return VatssaTheoryStage::oneAtATime($vatssaRequest->training_id, fn () => $this->declineNow($request, $vatssaRequest->fresh()));
    }

    private function declineNow(Request $request, VatssaRequest $vatssaRequest): RedirectResponse
    {
        $req = $this->open($vatssaRequest);
        $data = $request->validate(['note' => 'required|string|min:3|max:500']);

        $req->forceFill(['status' => VatssaRequest::DECLINED, 'closed_by' => Auth::id(), 'closed_at' => now(), 'closed_note' => $data['note']])->save();
        $this->theory->log($req->training, 'Request declined: ' . $req->label() . '. Reason: ' . $data['note'], Auth::user());

        return back()->withSuccess($req->label() . ' declined.');
    }

    private function open(VatssaRequest $req): VatssaRequest
    {
        if ($req->status !== VatssaRequest::OPEN) {
            throw ValidationException::withMessages(['request' => 'Someone has already handled this request.']);
        }

        return $req;
    }
}
