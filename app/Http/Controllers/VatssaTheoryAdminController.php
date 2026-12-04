<?php

namespace App\Http\Controllers;

use anlutro\LaravelSettings\Facade as Setting;
use App\Helpers\LogName;
use App\Jobs\VatssaTheoryJob;
use App\Models\Area;
use App\Models\Rating;
use App\Models\Training;
use App\Models\VatssaMessageTemplate;
use App\Models\VatssaTheoryExam;
use App\Models\VatssaTrainingMeta;
use App\Services\ActivityLogService;
use App\Services\VatssaMessageTemplates;
use App\Services\VatssaMoodleClient;
use App\Services\VatssaMoodleException;
use App\Services\VatssaPipelines;
use App\Services\VatssaTheoryStage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * VATSSA: the Theory exams page (which Moodle exam belongs to which rating or
 * endorsement) and the Email templates page (every templated email, the Reply-To, and
 * upstream's extra text per area, which used to have its own Notification templates page).
 * Admin only, through their own permissions.
 */
class VatssaTheoryAdminController extends Controller
{
    public function exams(VatssaMoodleClient $moodle): View
    {
        abort_unless(Auth::user()->hasPermission('vatssa.theory.exams.manage'), 403);

        $courses = [];
        $moodleError = null;
        try {
            $courses = $moodle->coursesWithQuizzes();
        } catch (VatssaMoodleException $e) {
            $moodleError = $e->getMessage();
        }

        return view('vatssa.admin.theory-exams', [
            'exams' => VatssaTheoryExam::with('rating')->get()->sortBy(fn ($e) => $e->rating?->name),
            'ratings' => Rating::orderBy('name')->get(),
            'courses' => $courses,
            'moodleError' => $moodleError,
        ]);
    }

    public function saveExam(Request $request): RedirectResponse
    {
        abort_unless(Auth::user()->hasPermission('vatssa.theory.exams.manage'), 403);
        $data = $request->validate([
            'rating_id' => 'required|exists:ratings,id',
            'moodle_course_id' => 'required|integer|min:1',
            // One quiz, one rating: a result is recorded for the rating its quiz belongs to.
            'moodle_quiz_id' => ['required', 'integer', 'min:1', Rule::unique('vatssa_theory_exams', 'moodle_quiz_id')->ignore($request->input('rating_id'), 'rating_id')],
            'moodle_cmid' => 'nullable|integer|min:1',
            'override_group_id' => 'nullable|integer|min:1',
            'lower_course_ids' => 'nullable|string|max:255',
            'active' => 'sometimes|boolean',
        ]);

        $lower = collect(preg_split('/[\s,]+/', (string) ($data['lower_course_ids'] ?? ''), -1, PREG_SPLIT_NO_EMPTY))
            ->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();

        $exam = VatssaTheoryExam::updateOrCreate(['rating_id' => $data['rating_id']], [
            'moodle_course_id' => $data['moodle_course_id'],
            'moodle_quiz_id' => $data['moodle_quiz_id'],
            'moodle_cmid' => $data['moodle_cmid'] ?? null,
            'override_group_id' => $data['override_group_id'] ?? null,
            'lower_course_ids' => $lower,
            'active' => $request->boolean('active', true),
        ]);

        // Students already enrolled for other ratings or the old course need the new one. Anyone not
        // enrolled at all is picked up by vatssa:theory-sync.
        if (VatssaTheoryStage::automation() && $exam->active && ($exam->wasRecentlyCreated || $exam->wasChanged())) {
            Training::whereIn('status', array_map(fn ($s) => $s->value, VatssaPipelines::WAITING))
                ->whereHas('ratings', fn ($q) => $q->where('ratings.id', $exam->rating_id))
                ->whereIn('id', VatssaTrainingMeta::where('enrolled', true)->where('moodle_sync_state', 'ok')->select('training_id'))
                ->pluck('id')->each(fn ($id) => VatssaTheoryJob::dispatch('reenrol', $id));
        }

        return back()->withSuccess('Exam saved.');
    }

    public function deleteExam(VatssaTheoryExam $exam): RedirectResponse
    {
        abort_unless(Auth::user()->hasPermission('vatssa.theory.exams.manage'), 403);
        // Results stay: a pass belongs to the rating, not to this mapping.
        $exam->delete();

        return back()->withSuccess('Exam mapping removed. Results are kept.');
    }

    public function templates(Request $request, VatssaMessageTemplates $templates): View
    {
        $canEmails = Auth::user()->hasPermission('vatssa.templates.manage');
        $areas = $this->editableAreas();
        abort_unless($canEmails || $areas->isNotEmpty(), 403);

        $rows = collect(VatssaMessageTemplates::DEFAULTS)->map(fn ($default, $key) => [
            'key' => $key,
            'label' => $default['label'],
            'customised' => VatssaMessageTemplate::whereKey($key)->exists(),
            ...$templates->get($key),
        ]);

        // An area is open when asked for, or when the emails are not this user's to edit.
        $currentArea = $areas->firstWhere('id', (int) $request->query('area')) ?? ($canEmails ? null : $areas->first());

        return view('vatssa.admin.templates', [
            'rows' => $rows,
            'canEmails' => $canEmails,
            'areas' => $areas,
            'currentArea' => $currentArea,
            'replyTo' => Setting::get('vatssaReplyTo') ?: config('vatssa.reply_to_default'),
            'automation' => (bool) VatssaTheoryStage::automation(),
        ]);
    }

    /**
     * Upstream's extra text per area: added under the request received, mentor assigned and
     * theory complete emails of that area's students. Same permission as upstream's page.
     */
    public function saveAreaText(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'area' => 'required|integer|exists:areas,id',
            'template_newreq' => 'nullable|string|max:5000',
            'template_newmentor' => 'nullable|string|max:5000',
            'template_pretraining' => 'nullable|string|max:5000',
        ]);
        $area = Area::findOrFail($data['area']);
        $this->authorize('modifyAreaTemplate', [Notification::class, $area]);

        foreach (VatssaMessageTemplates::AREA_FIELDS as $field) {
            $area->{$field} = trim((string) ($data[$field] ?? '')) ?: null;
        }
        $area->save();
        ActivityLogService::warning(LogName::Other, 'Training Notification Text Updated ― Area: ' . $area->name);

        return redirect()->route('vatssa.admin.templates', ['area' => $area->id])->withSuccess("Extra text for {$area->name} saved.");
    }

    /** @return Collection<int, Area> */
    private function editableAreas(): Collection
    {
        $user = Auth::user();
        if (! $user->can('viewTemplates', Notification::class)) {
            return collect();
        }

        return Area::orderBy('name')->get()->filter(fn (Area $area) => $user->can('modifyAreaTemplate', [Notification::class, $area]))->values();
    }

    public function saveTemplate(Request $request): RedirectResponse
    {
        abort_unless(Auth::user()->hasPermission('vatssa.templates.manage'), 403);

        if ($request->has('reply_to')) {
            $data = $request->validate(['reply_to' => 'required|email|max:255']);
            Setting::set('vatssaReplyTo', $data['reply_to']);
            Setting::save();

            return back()->withSuccess('Reply-To saved.');
        }

        $data = $request->validate([
            'key' => 'required|in:' . implode(',', array_keys(VatssaMessageTemplates::DEFAULTS)),
            'subject' => 'required|string|max:150',
            'body' => 'required|string|max:5000',
            'reset' => 'sometimes|boolean',
        ]);

        if ($request->boolean('reset')) {
            VatssaMessageTemplate::whereKey($data['key'])->delete();

            return back()->withSuccess('Template reset to the default text.');
        }

        VatssaMessageTemplate::updateOrCreate(['key' => $data['key']], ['subject' => $data['subject'], 'body' => $data['body'], 'updated_by' => Auth::id()]);

        return back()->withSuccess('Template saved.');
    }
}
