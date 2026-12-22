{{-- VATSSA theory stage: the staff bar at the top of the training page. The header (staff-head) says who and what
     needs doing; below it each block appears only when it applies to this training's stage, with only the buttons
     that make sense now. Every button opens one dialog (staff-dialogs, training-dialogs). Reads $vt. --}}
@php
    use App\Helpers\TrainingStatus;
    use App\Services\VatssaPipelines;

    $saOpen = $training->status->isOpen();
    $saActive = $training->status === TrainingStatus::ACTIVE_TRAINING;
    $saHasMentor = $training->mentors->isNotEmpty();
    $saPriority = VatssaPipelines::isPriority($training, $vt->meta);
    $saWaiting = $saOpen && ! $vt->inTheory && VatssaPipelines::isWaiting($training);
    $saPosition = $saWaiting && ! $saPriority ? VatssaPipelines::position($training) : null;
    $saFreeMentors = $trainingMentors->reject(fn ($m) => $training->mentors->contains($m->id));
    // A multi-rating training completes through upstream's Complete menu instead of the status button.
    $saActions = collect(\App\Services\VatssaTheoryStage::statusActions($training))
        ->reject(fn ($a) => $a['to'] === TrainingStatus::COMPLETED && $showCompletionControl);
    // Neither solo nor Pause without a mentor (priority list); Resume stays for leave already started.
    // In Awaiting exam Pause stays visible: pressing it explains what to undo first (2 Dec).
    $saPause = VatssaPipelines::inTraining($training) && ($vt->paused || $training->status === TrainingStatus::AWAITING_EXAM
        || app(\App\Services\VatssaPause::class)->whyNot($training) === null);
    // Solo: Active training and Awaiting exam (to bridge to the exam date), never S1 (2 Dec).
    $saSolo = \App\Services\VatssaTrainingRules::soloAllowed($training) && Auth::user()->can('create', [\App\Models\Endorsement::class, 'SOLO']);
    $saInterest = $saHasMentor && \App\Services\VatssaPipelines::inTraining($training)
        && ! $vt->paused
        && ! \App\Models\TrainingInterest::where('training_id', $training->id)->whereNull('confirmed_at')->where('expired', \App\Helpers\InterestStatus::NOT_EXPIRED)->where('deadline', '>', now())->exists();
    // Theory actions in the Theory stage; undoing an override on the waiting list or the priority list (4 Dec).
    $saBackToTheory = $vt->can->override && $vt->meta->isManual() && app(\App\Services\VatssaTheory::class)->canReturnToTheory($training);
    $saTheory = $vt->can->override && (($vt->theoryOpen && $vt->inTheory) || $saBackToTheory); // only when there is something to press
    // Only blocks with something to press are shown; the header already says where the training stands.
    $saStatus = $vt->can->update && ($saActions->isNotEmpty() || $training->status->isClosed() || $saSolo || $saInterest || $saPause
        || ($showCompletionControl && \App\Services\VatssaTheoryStage::canComplete($training, whole: false)));
    $saMentor = $saOpen && ! $vt->inTheory && $vt->can->update;
    $saAny = $saStatus || $saMentor || $saWaiting || $saTheory;
@endphp

@php
    // Redesign (3 Dec): one next step with one main button; every other action in one "More actions" menu,
    // grouped; the facts underneath without buttons. The dialogs are unchanged (staff-dialogs, training-dialogs).
    $saCanUpdate = $vt->can->update;
    $saComplete = $showCompletionControl && \App\Services\VatssaTheoryStage::canComplete($training, whole: false);
    $saCompleteWhole = \App\Services\VatssaTheoryStage::canComplete($training, whole: true);
    $saOutOfAttempts = $vt->inTheory && $vt->exams->contains(fn ($e) => ($r = \App\Models\VatssaTheoryResult::where('user_id', $training->user_id)->where('rating_id', $e->rating_id)->get())
        && ! $r->contains('passed', true) && $r->where('source', 'moodle')->where('passed', false)->whereNotNull('score_percent')->count() >= (int) config('vatssa.moodle.attempts_per_training', 3) + (int) $vt->meta->attempts_granted);
    $saByKey = $saActions->keyBy('key');

    // [label, icon, modal id or url, tone]; the first that applies is the next step.
    $saNext = null;
    $saNextText = null;
    if ($vt->paused && $saCanUpdate && $saPause) {
        [$saNext, $saNextText] = [['Resume', 'fa-play', '#vtResume', 'success'], 'On leave' . ($vt->meta->paused_until ? ' until ' . $vt->meta->paused_until->toEuropeanDate() . '. It resumes by itself.' : '.')];
    } elseif ($training->status->isClosed()) {
        $saNextText = $saByKey->has('Reopen') ? 'Closed. Reopen it if the student comes back.' : 'Closed.';
        if ($saCanUpdate && $saByKey->has('Reopen')) { $saNext = ['Reopen training', 'fa-rotate-right', '#vtStatusReopen', 'primary']; }
    } elseif ($vt->inTheory) {
        $saNextText = $saOutOfAttempts ? 'All exam attempts used. Grant more, or close the training.' : 'The student is doing the theory. It moves to the waiting list by itself once passed.';
        if ($saOutOfAttempts && $vt->can->override) { $saNext = ['Grant extra attempts', 'fa-plus', '#vtAttempts', 'primary']; }
        // No theory exam on these ratings (4 Dec): flagged; staff use Pass by override.
        if ($vt->exams->isEmpty()) {
            $saNextText = 'No theory exam is linked to these ratings. Use Pass by override to move the student on.';
            if ($vt->can->override) { $saNext = ['Pass by override', 'fa-forward', '#vtOverride', 'primary']; }
        }
    } elseif (($saWaiting || $saPriority) && ! $saHasMentor) {
        $saNextText = $saPriority ? 'On the priority list: assign the next free mentor here first.' : ($saPosition ? 'Number ' . $saPosition[0] . ' of ' . $saPosition[1] . ' on the ' . $vt->pipeline . ' waiting list.' : 'On the waiting list.');
        if ($saCanUpdate && $saFreeMentors->isNotEmpty()) { $saNext = ['Assign mentor', 'fa-user-plus', '#vtAssign', 'primary']; }
        // No mentor in this area at all (4 Dec): say so, with the button shown but greyed out, instead of hiding it.
        elseif ($saCanUpdate) {
            $saNextText .= ' No one in ' . $training->area?->name . ' has the mentor role yet: give someone the mentor role for this area, then assign them.';
            $saNext = ['Assign mentor', 'fa-user-plus', null, 'primary'];
        }
    } elseif ($saCanUpdate && $saCompleteWhole && $saByKey->has('Complete')) {
        [$saNext, $saNextText] = [['Complete training', 'fa-check', '#vtStatusComplete', 'success'], \App\Services\VatssaTrainingRules::mentorFinishes($training)
            ? (\App\Services\VatssaTheoryStage::mentorSaidReady($training) ? 'The mentor says the student is ready. No ' . \App\Services\VatssaTrainingRules::checkoutName($training) . ' needed.'
                : 'In training with ' . $training->mentors->pluck('name')->implode(', ') . '. No ' . \App\Services\VatssaTrainingRules::checkoutName($training) . ' needed: complete it when the mentor says the student is ready.')
            : 'The exam is passed.'];
    } elseif ($training->status === \App\Helpers\TrainingStatus::AWAITING_EXAM) {
        $saNextText = \App\Services\VatssaTrainingRules::mentorFinishes($training) ? 'Arranging the ' . \App\Services\VatssaTrainingRules::checkoutName($training) . '.' : 'Ready for the exam: book it, then file the exam report.';
    } elseif ($saActive && $saHasMentor) {
        $saNextText = 'In training with ' . $training->mentors->pluck('name')->implode(', ') . '.';
        if ($saCanUpdate && $saByKey->has('Ready')) { $saNext = [$saByKey['Ready']['label'], 'fa-flag-checkered', '#vtStatusReady', 'primary']; }
    }

    // Buttons shown next to Next (3 Dec): Grant solo while a solo can be issued (Active training, Awaiting exam).
    $saAlso = [];
    if ($saCanUpdate && $saSolo && $saHasMentor && ! $vt->paused) { $saAlso[] = ['Grant solo endorsement', 'fa-clock', route('endorsements.create.id', $training->user_id), 'success']; }

    // The menu: [group => [[label, icon, target, tone, desc]]]. A target starting with # opens a dialog; "form:" posts.
    $saMenu = [];
    if ($saCanUpdate) {
        $saRare = [];
        foreach ($saActions as $a) {
            if ($saNext && $saNext[2] === '#vtStatus' . $a['key']) { continue; }
            // The optional checkout of a Refresh, Transfer, Familiarisation or FSS goes last: it is rarely needed (4 Dec).
            if ($a['key'] === 'Ready' && \App\Services\VatssaTrainingRules::mentorFinishes($training)) {
                $saRare[] = [$a['label'], $a['icon'], '#vtStatus' . $a['key'], null, 'Rarely needed; it can be completed without one'];
                continue;
            }
            $saMenu['Status'][] = [$a['label'], $a['icon'], '#vtStatus' . $a['key'], $a['tone'] === 'danger' ? 'danger' : null, null];
        }
        if ($saComplete) {
            if ($canCompletePartially) { $saMenu['Status'][] = ['Complete one rating', 'fa-list-check', '#completePartialTraining', null, null]; }
            if ($saCompleteWhole && ! $saByKey->has('Complete')) { $saMenu['Status'][] = ['Complete the whole training', 'fa-check', '#completeWholeTraining', null, null]; }
        }
        if ($saSolo && ! $saAlso) { $saMenu['Status'][] = ['Grant solo endorsement', 'fa-clock', route('endorsements.create.id', $training->user_id), null, null]; }
        if ($saPause && ! ($saNext && $saNext[2] === '#vtResume')) { $saMenu['Status'][] = [$vt->paused ? 'Resume' : 'Pause (leave of absence)', $vt->paused ? 'fa-play' : 'fa-pause', $vt->paused ? '#vtResume' : '#vtPause', null, null]; }
        if ($saInterest) { $saMenu['Status'][] = ['Check activity', 'fa-envelope-circle-check', '#vtInterest', null, 'Ask the student to confirm they want to continue']; }
        if ($saMentor) {
            if (! ($saNext && $saNext[2] === '#vtAssign')) {
                $saMenu['Mentor'][] = [$saHasMentor ? 'Change mentor' : 'Assign mentor', $saHasMentor ? 'fa-people-arrows' : 'fa-user-plus', $saFreeMentors->isNotEmpty() ? '#vtAssign' : null, null,
                    $saFreeMentors->isNotEmpty() ? null : 'No ' . ($saHasMentor ? 'other ' : '') . 'mentor in ' . $training->area?->name . ' yet'];
            }
            if ($saHasMentor) { $saMenu['Mentor'][] = [\App\Services\VatssaPipelines::inTraining($training) ? 'Mentor lost' : 'Remove mentor', 'fa-user-slash', '#vtMentorLost', 'danger', null]; }
        }
    }
    if ($saWaiting && $vt->can->queue) {
        if ($saPriority) { $saMenu['Waiting list'][] = ['Back to the waiting list', 'fa-arrow-down', '#vtUnprioritise', null, null]; }
        else {
            $saMenu['Waiting list'][] = ['Move in the list', 'fa-up-down', '#vtMove', null, null];
            $saMenu['Waiting list'][] = ['Move to the priority list', 'fa-bolt', '#vtPrioritise', null, null];
        }
    }
    if ($saTheory) {
        if ($vt->inTheory) {
            $saMenu['Theory'][] = ['Pass by override', 'fa-forward', '#vtOverride', null, 'Counts as a pass of the rating'];
            if ($vt->exams->isNotEmpty() && ! ($saNext && $saNext[2] === '#vtAttempts')) { $saMenu['Theory'][] = ['Extra attempts', 'fa-plus', '#vtAttempts', null, null]; }
            $saMenu['Theory'][] = ['Sync Moodle now', 'fa-arrows-rotate', 'form:' . route('vatssa.training.moodle-retry', $training->id), null, 'Enrol again and read the attempts'];
            if (auth()->user()->can('vatssaMoodleLink', $training)) { $saMenu['Theory'][] = ['Link a Moodle account', 'fa-link', '#vtLink', null, 'Admins only: when the Moodle username is not the CID']; }
        }
        if ($saBackToTheory) { $saMenu['Theory'][] = [$vt->inTheory ? 'Undo the override' : 'Back to the Theory stage', 'fa-rotate-left', '#vtClear', 'danger', 'Undoes the theory override'];}
    }

    // No-shows (Daniël, 6 Dec): staff who manage the training add and remove them.
    // Only in training (Daniël, 22 Dec): no sessions are booked before a mentor. A wrong one can still be removed.
    if ($vt->can->update && $saOpen) {
        $saNoShows = $vt->noShows->whereNull('removed_at')->count();
        if (\App\Services\VatssaPipelines::inTraining($training)) { $saMenu['No-shows'][] = ['Add no-show', 'fa-user-xmark', '#vtNoShowAdd', null, \App\Models\VatssaNoShow::words($saNoShows) . ' so far']; }
        if ($saNoShows > 0) { $saMenu['No-shows'][] = ['Remove a no-show', 'fa-rotate-left', '#vtNoShows', null, null]; }
    }

    // Overrides, and undoing them (Daniël, 4 Dec: every override can be undone).
    if ($vt->can->override && $saOpen && ! $vt->meta->discord_override_by) {
        $saMenu['Overrides'][] = ['Waive Discord requirement', 'fa-user-shield', '#vtDiscord', null, 'The student can stay in training without being on the VATSSA Discord'];
    }
    if ($vt->can->override && $vt->meta->discord_override_by) {
        $saMenu['Overrides'][] = ['Remove Discord waiver', 'fa-rotate-left', 'form:' . route('vatssa.training.requirement', [$training->id, 'what' => 'discord', 'undo' => 1]), 'danger', 'The student must be on the VATSSA Discord again'];
    }
    if ($vt->can->override && (int) $vt->meta->attempts_granted > 0) {
        $saMenu['Overrides'][] = ['Take back extra attempts', 'fa-rotate-left', 'form:' . route('vatssa.training.attempts.revoke', $training->id), 'danger', (int) $vt->meta->attempts_granted . ' granted; attempts already used stay counted'];
    }
    if (! empty($saRare ?? [])) { $saMenu['Other'] = $saRare; }
@endphp

<div class="card shadow mb-4">
    @include('vatssa.training.staff-head')
</div>
{{-- The Actions card (4 Dec): what needs handling, the next step, and every staff control. --}}
@if($saAny || $saNextText || $vt->can->edit)
<div class="card shadow mb-4 vt-actions">
    <div class="card-body py-3">
        <div class="vt-actions-title"><i class="fas fa-screwdriver-wrench"></i> Actions</div>
        @include('vatssa.training.action-needed')
        <div class="vt-next">
            <div class="txt"><span class="lbl">Next</span>{{ $saNextText ?? 'Nothing waiting on staff.' }}</div>
            <div class="acts">
                @if($saNext && $saNext[2] === null)
                    <button type="button" class="btn btn-success" disabled title="No mentor in this area yet"><i class="fas {{ $saNext[1] }}"></i> {{ $saNext[0] }}</button>
                @elseif($saNext)
                    <button type="button" class="btn btn-{{ $saNext[3] === 'primary' ? 'success' : $saNext[3] }}" data-bs-toggle="modal" data-bs-target="{{ $saNext[2] }}"><i class="fas {{ $saNext[1] }}"></i> {{ $saNext[0] }}</button>
                @endif
                @foreach($saAlso as [$alsoLabel, $alsoIcon, $alsoHref, $alsoTone])
                    <a href="{{ $alsoHref }}" class="btn btn-outline-{{ $alsoTone }}"><i class="fas {{ $alsoIcon }}"></i> {{ $alsoLabel }}</a>
                @endforeach
                @can('comment', [\App\Models\TrainingActivity::class, $training])
                    <button type="button" class="btn btn-outline-success" data-vt-comment><i class="fas fa-comment"></i> Add comment</button>
                @endcan
                @if($saMenu)
                    <div class="btn-group">
                        <button type="button" class="btn btn-outline-success dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false" data-bs-auto-close="outside">More actions</button>
                        <ul class="dropdown-menu dropdown-menu-end vt-menu shadow">
                            @foreach($saMenu as $group => $items)
                                <li><h6 class="dropdown-header">{{ $group }}</h6></li>
                                @foreach($items as [$label, $icon, $target, $tone, $desc])
                                    <li>
                                    @if($target === null)
                                        <span class="dropdown-item disabled"><i class="fas {{ $icon }}"></i><span>{{ $label }}@if($desc)<span class="desc">{{ $desc }}</span>@endif</span></span>
                                    @elseif(str_starts_with($target, 'form:'))
                                        <form method="POST" action="{{ substr($target, 5) }}">@csrf<button type="submit" class="dropdown-item {{ $tone === 'danger' ? 'text-danger' : '' }}" @if($tone === 'danger') onclick="return confirm('{{ $label }}?')" @endif><i class="fas {{ $icon }}"></i><span>{{ $label }}@if($desc)<span class="desc">{{ $desc }}</span>@endif</span></button></form>
                                    @elseif(str_starts_with($target, '#'))
                                        <button type="button" class="dropdown-item {{ $tone === 'danger' ? 'text-danger' : '' }}" data-bs-toggle="modal" data-bs-target="{{ $target }}"><i class="fas {{ $icon }}"></i><span>{{ $label }}@if($desc)<span class="desc">{{ $desc }}</span>@endif</span></button>
                                    @else
                                        <a class="dropdown-item" href="{{ $target }}"><i class="fas {{ $icon }}"></i><span>{{ $label }}@if($desc)<span class="desc">{{ $desc }}</span>@endif</span></a>
                                    @endif
                                    </li>
                                @endforeach
                                @unless($loop->last)<li><hr class="dropdown-divider"></li>@endunless
                            @endforeach
                        </ul>
                    </div>
                @endif
                @if($vt->can->edit) {{-- Edit training: an icon, last on the right (4 Dec) --}}
                    <a href="{{ route('training.edit', $training->id) }}" class="btn btn-outline-success" title="Edit training: type, ratings and details" aria-label="Edit training"><i class="fas fa-pencil"></i></a>
                @endif
            </div>
        </div>
        @if(! $vt->can->queue && $saWaiting)<p class="small vt-muted mb-0 mt-2">Only the ATC Training Manager can change the order of the waiting list.</p>@endif
    </div>
</div>
@endif

@include('vatssa.training.staff-dialogs', ['saActive' => $saActive, 'saWaiting' => $saWaiting, 'saPriority' => $saPriority, 'saFreeMentors' => $saFreeMentors, 'saActions' => $saActions])
