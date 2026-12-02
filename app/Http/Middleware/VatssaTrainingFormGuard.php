<?php

namespace App\Http\Middleware;

use App\Helpers\TrainingStatus;
use App\Jobs\VatssaTheoryJob;
use App\Models\Rating;
use App\Models\Training;
use App\Models\User;
use App\Models\VatssaTrainingMeta;
use App\Services\VatssaDiscordGate;
use App\Services\VatssaPipelines;
use App\Services\VatssaTheory;
use App\Services\VatssaTheoryStage;
use App\Services\VatssaTrainingRules;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * VATSSA theory stage: checks upstream's training forms before the controller runs, so a
 * refused change leaves no trace (upstream writes the timeline line, attaches mentors and
 * sends the mentor email before it saves the status). Added to the routes by
 * VatssaTheoryStage::ratingsChange(). The rules themselves live in VatssaTheoryStage,
 * VatssaTrainingRules and VatssaTheory; this only applies them per route.
 *
 * - training.update.details: only allowed status moves; one mentor; no mentor in the
 *   Theory stage. Afterwards VatssaTheory::mentorsChanged (auto Active, Needs a new mentor).
 * - training.action.complete(part): VatssaTheoryStage::canComplete.
 * - training.store, training.update.request: VatssaTrainingRules for type and ratings; a
 *   change of ratings needs training.ratings.change and In queue or Pre-training, and
 *   theory and enrolment are worked out again afterwards.
 */
class VatssaTrainingFormGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        $training = $request->route('training');
        $training = $training instanceof Training ? $training : Training::find($training);
        $user = $request->user();
        if ((! $training && $request->route()?->getName() !== 'training.store') || ! $user) {
            return $next($request);
        }

        $name = $request->route()?->getName();
        $theory = app(VatssaTheory::class);

        if ($name === 'training.update.details') {
            // The form also sends the mentor and pause it was opened with: from an old page that
            // would undo someone else's change.
            if ($request->filled('vt_state') && ! hash_equals(VatssaTheoryStage::pageState($training), (string) $request->input('vt_state'))) {
                return back()->withErrors(['status' => 'This training has changed since you opened the page. Nothing was changed; check it and try again.']);
            }
            // Only Pause and Resume change the pause (VatssaPause): here it always stays as it is.
            $training->paused_at ? $request->merge(['paused_at' => 'on']) : $request->offsetUnset('paused_at');

            $done = VatssaTrainingMeta::peek($training)->theoryDone();
            $status = $request->input('status');
            $target = is_numeric($status) ? TrainingStatus::tryFrom((int) $status) : null;

            if ($target !== null && $target !== $training->status && ! in_array($target, VatssaTheoryStage::allowedTargets($training), true)) {
                return back()->withInput()->withErrors(['status' => $target->label() . ': ' . VatssaTheoryStage::whyNot($training, $target)]);
            }

            // Also checked when it is saved, but by then upstream has written the timeline line.
            if ($target?->isOpen() && $training->status->isClosed() && ! VatssaTrainingMeta::peek($training)->discord_override_by
                && ! app(VatssaDiscordGate::class)->allows((int) $training->user_id)) {
                return back()->withInput()->withErrors(['status' => 'This member is not on the VATSSA Discord. Reopening needs a Discord override.']);
            }

            // A closed training can still hold its old mentor (closed before the theory stage, or an
            // import). Reopening never brings them back: it would be refused in the Theory stage, and
            // would start Active training from the waiting list. Upstream detaches when none is sent.
            if ($training->status->isClosed()) {
                $request->offsetUnset('mentors');
            }

            if (count(array_filter((array) $request->input('mentors', []))) > 1) {
                return back()->withInput()->withErrors(['mentors' => 'A training has one mentor. Use Change mentor to replace them.']);
            }

            $staysInTheory = $target === null
                ? $theory->inTheoryStage($training)
                : (! $done && in_array($target, VatssaPipelines::WAITING, true));
            if ($staysInTheory && array_filter((array) $request->input('mentors', [])) !== []) {
                return back()->withInput()->withErrors(['mentors' => 'A training has no mentor until its theory is passed, overridden or not required.']);
            }

            $before = $training->mentors()->pluck('users.id')->all();
            $response = $next($request);

            if (! session()->has('errors') && ($fresh = $training->fresh())) {
                $theory->mentorsChanged($fresh, $user, $before);
            }

            return $response;
        }

        if ($name === 'training.action.complete' || $name === 'training.action.completepart') {
            if (! VatssaTheoryStage::canComplete($training, whole: $name === 'training.action.complete')) {
                return back()->withErrors(VatssaTrainingRules::mentorFinishes($training)
                    ? VatssaTheoryStage::whyNot($training, TrainingStatus::COMPLETED)
                    : 'Completing needs a passed exam report, and for the whole training the Awaiting exam status.');
            }

            return $next($request);
        }

        if ($name === 'training.update.request') {
            $before = $training->ratings()->pluck('ratings.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            $after = collect((array) $request->input('ratings', []))->map(fn ($id) => (int) $id)->filter()->sort()->values()->all();
            if ($after === []) { // upstream takes every rating off before it notices
                return back()->withInput()->withErrors(['ratings' => 'Choose at least one rating. Nothing was changed.']);
            }
            if ($before !== $after && ! ($user->hasPermission('training.ratings.change') && VatssaPipelines::isWaiting($training))) {
                abort(403, 'Ratings can only be changed in In queue or Pre-training, by the ATC Training Manager or an admin.');
            }
        }

        if ($name === 'training.store' || $name === 'training.update.request') {
            $subject = $name === 'training.store'
                ? User::find((int) ($request->input('user_id') ?: $user->id))
                : $training->user;
            $ids = $request->filled('training_level') ? explode('+', (string) $request->input('training_level')) : (array) $request->input('ratings', []);
            $type = (int) ($request->input('type') ?: ($name === 'training.store' ? 1 : $training->type));
            $changed = $name === 'training.store'
                || $type !== (int) $training->type
                || collect($ids)->map(fn ($id) => (int) $id)->sort()->values()->all() !== $training->ratings()->pluck('ratings.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            if ($subject && $ids !== [] && $changed) {
                $ratings = Rating::whereIn('id', array_map('intval', $ids))->get();
                $areaId = (int) ($request->input('training_area') ?: $training?->area_id);
                $problem = VatssaTrainingRules::problem($subject, $type, $ratings, $areaId ?: null);
                if ($problem !== null) {
                    return back()->withInput()->withErrors(['type' => $problem]);
                }

                // Hours, for trainings staff create (a student's own application is checked by upstream).
                // training.override may create it anyway, with a reason that goes on the timeline.
                if ($name === 'training.store' && ! $request->filled('training_level') && $areaId
                    && in_array($type, [VatssaTrainingRules::STANDARD, VatssaTrainingRules::FAST_TRACK], true)
                    && ($hours = VatssaTrainingRules::hoursProblem($subject, $ratings, $areaId)) !== null) {
                    $reason = trim((string) $request->input('hoursOverrideReason'));
                    if (! ($request->boolean('hoursOverride') && $user->hasPermission('training.override') && mb_strlen($reason) >= 3)) {
                        return back()->withInput()->withErrors(['type' => $hours]);
                    }
                    VatssaTheoryStage::$pendingHoursOverride = ['by' => $user->id, 'text' => 'Created below the hour requirement (' . $hours . '). Reason: ' . mb_substr($reason, 0, 500)];
                }
            }
            if ($name === 'training.store') {
                // Waive Moodle from the start (training.override): saved before enrolment is queued.
                if ($request->boolean('moodleOverride') && ! $request->filled('training_level') && $user->hasPermission('training.override')) {
                    $reason = trim((string) $request->input('moodleOverrideReason'));
                    if (mb_strlen($reason) < 3) {
                        return back()->withInput()->withErrors(['moodleOverrideReason' => 'The Moodle override needs a reason.']);
                    }
                    VatssaTheoryStage::$pendingMoodleOverride = ['by' => $user->id, 'reason' => mb_substr($reason, 0, 500)];
                }

                return $next($request);
            }
        }

        if ($name === 'training.update.request') {
            if ($before === $after) {
                return $next($request);
            }

            $response = $next($request);

            $fresh = $training->fresh();
            $now = $fresh?->ratings()->pluck('ratings.id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            if ($fresh && $now !== $before) {
                $theory->ratingsChanged($fresh, $user);
                VatssaTheoryJob::dispatch('reenrol', $fresh->id);
            }

            return $response;
        }

        return $next($request);
    }
}
