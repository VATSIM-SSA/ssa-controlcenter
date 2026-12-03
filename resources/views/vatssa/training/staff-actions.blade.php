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
    $saTheory = $vt->theoryOpen && $vt->can->override && ($vt->inTheory || $vt->meta->isManual()); // only when there is something to press
    // Only blocks with something to press are shown; the header already says where the training stands.
    $saStatus = $vt->can->update && ($saActions->isNotEmpty() || $training->status->isClosed() || $saSolo || $saInterest || $saPause
        || ($showCompletionControl && \App\Services\VatssaTheoryStage::canComplete($training, whole: false)));
    $saMentor = $saOpen && ! $vt->inTheory && $vt->can->update;
    $saAny = $saStatus || $saMentor || $saWaiting || $saTheory;
@endphp

<div class="card shadow mb-4">
    @include('vatssa.training.staff-head')
    @if($saAny)
    <div class="card-body border-top pt-3"><div class="vt-sbar">

        @if($saStatus)
        <div class="blk">
            <div class="lbl">Status</div>
            <div class="now">{{ $training->status->label() }}
                @if($vt->inTheory)<span class="sub">Moves to the waiting list by itself once the theory is passed</span>
                @elseif($saWaiting && ! $saPriority)<span class="sub">Starts Active training when a mentor is assigned</span>
                @elseif($training->status->isClosed() && $training->user->hasActiveTrainings(true))<span class="sub">Cannot be reopened: the student has another open training</span>@endif</div>
            <div class="btns">
                @if($vt->can->update)
                    @foreach($saActions as $a)
                        <button type="button" class="btn btn-sm btn-outline-{{ $a['tone'] }}" data-bs-toggle="modal" data-bs-target="#vtStatus{{ $a['key'] }}"><i class="fas {{ $a['icon'] }}"></i> {{ $a['label'] }}</button>
                    @endforeach
                    @if($showCompletionControl && \App\Services\VatssaTheoryStage::canComplete($training, whole: false))
                        <div class="btn-group">
                            <button class="btn btn-sm btn-outline-success dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false"><i class="fas fa-check"></i> Complete</button>
                            <div class="dropdown-menu">
                                @if($canCompletePartially)<button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#completePartialTraining"><i class="fas fa-list-check me-1"></i>Complete one rating</button>@endif
                                @if(\App\Services\VatssaTheoryStage::canComplete($training, whole: true))<button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#completeWholeTraining"><i class="fas fa-check me-1"></i>Complete the whole training</button>@endif
                            </div>
                        </div>
                    @endif
                    @if($saSolo)<a href="{{ route('endorsements.create.id', $training->user_id) }}" class="btn btn-sm btn-outline-primary"><i class="fas fa-clock"></i> Grant solo endorsement</a>@endif
                    @if($saPause)
                        <button type="button" class="btn btn-sm {{ $vt->paused ? 'btn-outline-success' : 'btn-outline-primary' }}" data-bs-toggle="modal" data-bs-target="{{ $vt->paused ? '#vtResume' : '#vtPause' }}"><i class="fas {{ $vt->paused ? 'fa-play' : 'fa-pause' }}"></i> {{ $vt->paused ? 'Resume' : 'Pause' }}</button>
                    @endif
                    @if($saInterest)
                        <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#vtInterest"><i class="fas fa-envelope-circle-check"></i> Check activity</button>
                    @endif
                @endif
            </div>
        </div>

        @endif

        @if($saMentor)
            <div class="blk">
                <div class="lbl">Mentor</div>
                <div class="now">
                    @if($saHasMentor){{ $training->mentors->pluck('name')->implode(', ') }}
                    @elseif($saPriority)<span class="text-danger"><i class="fas fa-bolt"></i> Priority: needs a mentor</span><span class="sub">{{ $vt->meta->priority_reason }}</span>
                    @elseif($vt->paused && $saActive)<span class="vt-muted">No mentor during the leave</span><span class="sub">Joins the priority list {{ $vt->meta->paused_until ? 'on ' . $vt->meta->paused_until->toEuropeanDate() : 'when the pause ends' }}</span>
                    @else<span class="vt-muted">No mentor yet</span>@endif
                </div>
                <div class="btns">
                    @if($vt->can->update)
                        @if($saFreeMentors->isNotEmpty())
                            <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#vtAssign"><i class="fas {{ $saHasMentor ? 'fa-people-arrows' : 'fa-user-plus' }}"></i> {{ $saHasMentor ? 'Change mentor' : 'Assign mentor' }}</button>
                        @else
                            <span class="d-inline-block" tabindex="0" title="No {{ $saHasMentor ? 'other ' : '' }}mentor in {{ $training->area?->name }} yet">
                                <button type="button" class="btn btn-sm btn-outline-primary" disabled><i class="fas {{ $saHasMentor ? 'fa-people-arrows' : 'fa-user-plus' }}"></i> {{ $saHasMentor ? 'Change mentor' : 'Assign mentor' }}</button></span>
                        @endif
                        @if($saHasMentor)
                            <button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#vtMentorLost"><i class="fas fa-user-slash"></i> {{ \App\Services\VatssaPipelines::inTraining($training) ? 'Mentor lost' : 'Remove mentor' }}</button>
                        @endif
                    @endif
                </div>
            </div>
        @endif

        @if($saWaiting)
            <div class="blk">
                <div class="lbl">Waiting list ({{ $vt->pipeline }})</div>
                <div class="now">
                    @if($saPriority)<span class="text-danger"><i class="fas fa-bolt"></i> On the priority list</span><span class="sub">Ahead of the waiting list since {{ $vt->meta->mentor_lost_at->toEuropeanDate() }}</span>
                    @else @if($saPosition)#{{ $saPosition[0] }} of {{ $saPosition[1] }}@else On the list @endif
                        <span class="sub">Queue date {{ VatssaPipelines::since($training, $vt->meta)->toEuropeanDate() }}</span>@endif
                </div>
                <div class="btns">
                    @if($vt->can->queue)
                        @if($saPriority)
                            <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#vtUnprioritise"><i class="fas fa-arrow-down"></i> Back to the waiting list</button>
                        @else
                            <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#vtMove"><i class="fas fa-up-down"></i> Move in the list</button>
                            <button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#vtPrioritise"><i class="fas fa-bolt"></i> Move to priority</button>
                        @endif
                    @else
                        <span class="small vt-muted">Only the ATC Training Manager can change the order.</span>
                    @endif
                </div>
            </div>
        @endif

        @if($saTheory)
            <div class="blk">
                <div class="lbl">Theory</div>
                <div class="now">{{ \App\Models\VatssaTrainingMeta::label($vt->meta->theory_state) }}</div>
                <div class="btns">
                    @if($vt->inTheory)
                        <button type="button" class="btn btn-sm btn-outline-success" data-bs-toggle="modal" data-bs-target="#vtOverride"><i class="fas fa-forward"></i> Pass by override</button>
                        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#vtNotRequired"><i class="fas fa-ban"></i> Not required</button>
                        @if($vt->exams->isNotEmpty())<button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#vtAttempts"><i class="fas fa-plus"></i> Extra attempts</button>@endif
                        <div class="btn-group">
                            <button type="button" class="btn btn-sm btn-outline-primary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="fas fa-school"></i> Moodle</button>
                            <ul class="dropdown-menu vt-menu shadow">
                                <li><form method="POST" action="{{ route('vatssa.training.moodle-retry', $training->id) }}">@csrf<button type="submit" class="dropdown-item"><i class="fas fa-arrows-rotate"></i><span>Sync now<span class="desc">Enrol again and read the attempts</span></span></button></form></li>
                                <li><button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#vtLink"><i class="fas fa-link"></i><span>Link an account<span class="desc">When the Moodle username is not the CID</span></span></button></li>
                                @unless($vt->meta->moodle_override_by)<li><button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#vtMoodle"><i class="fas fa-school-circle-xmark"></i><span>Waive Moodle<span class="desc">No account or enrolment needed</span></span></button></li>@endunless
                            </ul>
                        </div>
                    @endif
                    @if($vt->meta->isManual())
                        <button type="button" class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#vtClear"><i class="fas fa-rotate-left"></i> {{ $vt->inTheory ? 'Undo the override' : 'Back to the Theory stage' }}</button>
                    @endif
                </div>
            </div>
        @endif
    </div></div>
    @endif
</div>

@include('vatssa.training.staff-dialogs', ['saActive' => $saActive, 'saWaiting' => $saWaiting, 'saPriority' => $saPriority, 'saFreeMentors' => $saFreeMentors, 'saActions' => $saActions])
