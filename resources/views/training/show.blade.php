@extends('layouts.app')

@section('title', 'Training')
@section('title-flex')
    <div>
        @can('close', $training)
            <a href="{{ route('training.action.close', $training->id) }}" onclick="return confirm('Are you sure you want to close your training?')" class="btn btn-danger"><i class="fas fa-xmark"></i> Close my training</a>
        @endcan
        @include('vatssa.training.training-dialogs') {{-- VATSSA --}}
        @isset($vt) @include('vatssa.training.no-shows') @endisset {{-- VATSSA --}}
        @can('togglePreTrainingCompleted', $training)
            @if($training->pre_training_completed)
                <a href="{{ route('training.action.pretraining', $training->id) }}" onclick="return confirm('Are you sure you want to mark this pre-training as not completed?')" class="btn btn-primary"><i class="fas fa-xmark"></i> Mark pre-training as not completed</a>
            @else
                <a href="{{ route('training.action.pretraining', $training->id) }}" onclick="return confirm('Are you sure you want to mark this pre-training as completed?')" class="btn btn-success"><i class="fas fa-check"></i> Mark pre-training as completed</a>
            @endif
        @endcan
    </div>
@endsection
@section('content')

@if($training->status === \App\Helpers\TrainingStatus::CLOSED_BY_SYSTEM || $training->status === \App\Helpers\TrainingStatus::CLOSED_BY_STAFF)
    <div class="alert alert-warning" role="alert">
        <b>Training is closed with reason: </b>
        @if(isset($training->closed_reason))
            {{ $training->closed_reason }}
        @else
            No reason given
        @endif
    </div>
@endif

@if($training->status === \App\Helpers\TrainingStatus::CLOSED_BY_STUDENT)
    <div class="alert alert-warning" role="alert">
        <b>Training closed by student</b>
    </div>
@endif

<div id="otl-alert" class="alert alert-info" style="display: none" role="alert">
    <b id="otl-type"></b><br>
    <i class="fa fa-clock"></i>&nbsp;Valid for 7 days<br>
    <i class="fa fa-link"></i>&nbsp;<a id="otl-link" href=""></a>&nbsp;<button type="button" id="otl-link-copy-btn" class="btn btn-sm"><i class="fas fa-copy"></i></button>
</div>

@php $vtOwn = \App\Services\VatssaTheoryStage::on() && Auth::id() === $training->user_id; @endphp
@if($vtOwn) {{-- VATSSA (4 Dec): My training lives here now: the steps and what to do, above the name --}}
    @php $vtJourney = app(\App\Http\Controllers\VatssaTheoryPagesController::class)->journey($training); @endphp
    @include('vatssa.training.journey', $vtJourney)
@endif
@if($vt->barShown) @include('vatssa.training.staff-actions') @endif {{-- VATSSA: one staff bar; $vt comes from the training.show composer --}}
@if(! $vt->barShown && \App\Services\VatssaTheoryStage::on()) {{-- VATSSA (3 Dec): mentors and the student get the same header, without staff actions --}}
    <div class="card shadow mb-4">@include('vatssa.training.staff-head', ['shViewer' => true])</div>
@endif
@php
    $vtHead = \App\Services\VatssaTheoryStage::on() || $vt->barShown;
    // One layout for everyone while the stage is on (Daniël, 4 Dec). Past the Theory stage the reports take the wide
    // column on the left and the timeline the right; theory and the application fold away. In the Theory stage the
    // theory stays open and first. Mentors and the student: requests fold, and interest confirmations show only while
    // one waits for the student's answer.
    $vtNew = \App\Services\VatssaTheoryStage::on();
    $vtSwap = $vtNew && ! $vt->inTheory;
    $vtViewer = $vtNew && ! $vt->barShown;
@endphp

@if($vtNew) @include('vatssa.training.contact-card') @endif {{-- VATSSA (22 Dec): how student and mentor reach each other --}}
@if($vtNew) {{-- VATSSA (4 Dec): one wide box with a tab per section; the sections below move into it (script at the end) --}}
<div class="card shadow mb-4 vt-tabbox" id="vtTabBox" data-training="{{ $training->id }}">
    <div class="vt-tabnav" role="tablist"></div>
    <div class="vt-tabbody"></div>
</div>
@endif
<div class="row {{ $vtSwap ? 'vt-swap-row' : '' }}"> {{-- VATSSA: on a phone, reports then timeline then the rest (4 Dec) --}}
    <div class="{{ $vtHead ? 'd-none' : 'col-xl-3 col-md-12 col-sm-12 mb-12' }}"> {{-- VATSSA: empty when the header shows --}}
        @unless($vtHead) {{-- VATSSA: the header replaces the details card --}}
        <div class="card shadow mb-2">
            <div class="card-header bg-primary py-3 d-flex flex-row column-gap-3 pe-0">
                <h6 class="m-0 fw-bold text-white flex-grow-1">
                    <i class="fas fa-flag"></i>&nbsp;{{ $training->user->first_name }}'s training for {{ $training->getInlineRatings() }}
                </h6>

                @if(\App\Services\VatssaTheoryStage::on()) {{-- VATSSA: mentor requests go to the shared board --}}
                    <div class="me-3">@include('vatssa.training.request-menu')</div> {{-- clear of the edge: this header has no right padding --}}
                @else
                @can('create', [\App\Models\Task::class])
                    <button class="btn btn-light btn-icon dropdown-toggle" type="button" id="dropdownMenuButton" data-bs-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                        <i class="fas fa-hand"></i> Request
                    </button>
                    <div class="dropdown">
                        <div class="dropdown-menu" aria-labelledby="dropdownMenuButton">
                            @foreach($requestTypes as $requestType)
                                @if($requestType->allowNonVatsimRatings() == true || ($requestType->allowNonVatsimRatings() == false && $training->hasVatsimRatings() == true))
                                    <button class="dropdown-item" data-bs-toggle="modal" data-bs-target="#{{ Str::camel($requestType->getName()) }}">
                                        <i class="fas {{ $requestType->getIcon() }}"></i>&nbsp;
                                        {{ $requestType->getName() }}
                                    </button>
                                @endif
                            @endforeach
                        </div>
                    </div>
                @endcan
                @endif {{-- VATSSA --}}

            </div>
            <div class="card-body">
                <dl class="copyable">
                    <dt>State</dt>
                    <dd>
                        <i class="{{ $training->status->icon() }} text-{{ $training->status->color() }}"></i>
                        {{ $training->status->label() }}
                        @include('vatssa.training.theory-badge') {{-- VATSSA: replaces the pre-training tick --}}
                        {{ isset($training->paused_at) ? ' (PAUSED)' : '' }}
                    </dd>

                    <dt>Type</dt>
                    <dd><i class="{{ $types[$training->type]["icon"] }} text-primary"></i>&ensp;{{ $types[$training->type]["text"] }}</dd>

                    <dt>Level</dt>
                    <dd class="separator pb-3">
                        @foreach($training->ratings as $rating)
                            <div>
                                @if($rating->pivot->completed_at)
                                    <i class="fas fa-check text-success"></i>&nbsp;{{ $rating->name }}
                                    <span class="text-muted">({{ \Carbon\Carbon::parse($rating->pivot->completed_at)->toEuropeanDate() }})</span>
                                @else
                                    {{ $rating->name }}
                                @endif
                            </div>
                        @endforeach
                    </dd>

                    <dt class="pt-2">Vatsim ID</dt>
                    <dd>
                        <a href="{{ route('user.show', $training->user->id) }}">
                            {{ $training->user->id }}
                        </a>
                        <button type="button" onclick="navigator.clipboard.writeText('{{ $training->user->id }}')"><i class="fas fa-copy"></i></button>
                        <a href="https://stats.vatsim.net/stats/{{ $training->user->id }}" target="_blank" title="VATSIM Stats" class="link-btn me-1"><i class="fas fa-chart-simple"></i></button></a>
                        @if($training->user->division == 'EUD')
                            <a href="https://core.vateud.net/manage/controller/{{ $training->user->id }}/view" target="_blank" title="VATEUD Core Profile" class="link-btn"><i class="fa-solid fa-earth-europe"></i></button></a>
                        @endif
                    </dd>

                    <dt>Name</dt>
                    <dd class="separator pb-3"><a href="{{ route('user.show', $training->user->id) }}">{{ $training->user->name }}</a><button type="button" onclick="navigator.clipboard.writeText('{{ $training->user->first_name.' '.$training->user->last_name }}')"><i class="fas fa-copy"></i></button></dd>

                    <dt class="pt-2">Area</dt>
                    <dd>{{ $training->area->name }}</dd>

                    <dt>Mentor</dt>
                    <dd class="separator pb-3">{{ !empty($training->getInlineMentors()) ? $training->getInlineMentors() : '-' }}</dd>

                    <dt class="pt-2">Period</dt>
                    <dd>
                        @if ($training->started_at == null && $training->closed_at == null)
                            Training not started
                        @elseif ($training->closed_at == null)
                            {{ $training->started_at->toEuropeanDate() }} -
                        @elseif ($training->started_at != null)
                            {{ $training->started_at->toEuropeanDate() }} - {{ $training->closed_at->toEuropeanDate() }}
                        @else
                            N/A
                        @endif
                    </dd>

                    <dt>Applied</dt>
                    <dd>{{ $training->created_at->toEuropeanDate() }}</dd>

                    <dt>Closed</dt>
                    <dd>
                        @if ($training->closed_at != null)
                            {{ $training->closed_at->toEuropeanDate() }}
                        @else
                            -
                        @endif
                    </dd>
                </dl>

                @unless(\App\Services\VatssaTheoryStage::on()) {{-- VATSSA: in the staff bar while the stage is on --}}
                <div class="btn-group" role="group" aria-label="Training actions">
                    @can('edit', [\App\Models\Training::class, $training])
                        <a href="{{ route('training.edit', $training->id) }}" class="btn btn-outline-primary btn-icon"><i class="fas fa-pencil"></i>&nbsp;Edit training</a>
                    @endcan

                    @if($showCompletionControl)
                        @can('update', $training)
                            <div class="btn-group" role="group">
                                <button class="btn btn-outline-success btn-icon dropdown-toggle" type="button" id="completionMenuButton" data-bs-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                                    <i class="fas fa-check me-1"></i>Complete training
                                </button>
                                <div class="dropdown-menu" aria-labelledby="completionMenuButton">
                                    @if($canCompletePartially)
                                        <button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#completePartialTraining">
                                            <i class="fas fa-list-check me-1"></i>Complete partial training
                                        </button>
                                    @endif
                                    <button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#completeWholeTraining">
                                        <i class="fas fa-check me-1"></i>Mark training as completed
                                    </button>
                                </div>
                            </div>
                        @endcan
                    @endif
                </div>
                @endunless {{-- VATSSA --}}
            </div>
        </div>
        @endunless {{-- VATSSA: details card --}}

        @if(! \App\Services\VatssaTheoryStage::on()) {{-- VATSSA: replaced by the staff bar while the stage is on --}}
        @can('update', $training)
            <div class="card shadow mb-4">

                <div class="card-body">
                    <form action="{{ route('training.update.details', ['training' => $training->id]) }}" method="POST">
                        @method('PATCH')
                        @csrf

                        <div class="mb-3">

                            @if($activeTrainingInterest)
                                <div class="alert alert-warning" role="alert">
                                    <i class="fas fa-exclamation-triangle"></i>&nbsp;This training has an active interest request pending.
                                </div>
                            @endif

                            <label class="form-label" for="trainingStateSelect">Select training state</label>
                            <select class="form-select" name="status" id="trainingStateSelect" @if(Auth::user()->cannot('update', $training)) disabled @endif>
                                @foreach(\App\Helpers\TrainingStatus::cases() as $status)
                                    @if($status->isAssignableByStaff())
                                        <option value="{{ $status->value }}" @selected($training->status === $status)>{{ $status->label() }}</option>
                                    @endif
                                @endforeach
                            </select>
                        </div>

                        <div class="mb-3" id="closedReasonInput" style="display: none">
                            <label class="form-label" for="trainingCloseReason">Closed reason</label>
                            <input type="text" id="trainingCloseReason" class="form-control" name="closed_reason" placeholder="{{ $training->closed_reason }}" maxlength="65">
                        </div>

                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="check1" name="paused_at" {{ $training->paused_at ? "checked" : "" }} @if(Auth::user()->cannot('update', $training)) disabled @endif>
                            <label class="form-check-label" for="check1">
                                Paused
                                @if(isset($training->paused_at))
                                    <span class='badge bg-danger'>{{ \Carbon\Carbon::create($training->paused_at)->diffForHumans(['parts' => 2]) }}</span>
                                @endif
                            </label>
                        </div>

                        <hr>

                        @can('update', $training)
                        <div class="mb-3">
                            <label class="form-label" for="assignMentors">Assigned mentors: <span class="badge bg-secondary">Ctrl/Cmd+Click</span> to select multiple</label>
                            <select multiple class="form-select" name="mentors[]" id="assignMentors">
                                @foreach($trainingMentors as $mentor)
                                    <option value="{{ $mentor->id }}" {{ ($training->mentors->contains($mentor->id)) ? "selected" : "" }}>{{ $mentor->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        @endcan

                        <button type="submit" id="training-submit-btn" class="btn btn-primary" onclick="handleSubmit(event)">Save
                            <div class="submit-spinner spinner-border spinner-border-sm" role="status" style="display: none;">&nbsp;</div>
                        </button>

                    </form>
                </div>
            </div>
        @endcan
        @endif {{-- VATSSA --}}

    </div>

    <div class="{{ $vtNew ? 'vt-src' : '' }} {{ $vtSwap ? 'col-xl-5 order-xl-2 vt-col' : ($vtHead ? 'col-xl-7' : 'col-xl-4') }} col-md-6 col-sm-12 mb-12 {{ $vtNew ? 'd-flex flex-column' : '' }}"> {{-- VATSSA --}}

        <div data-vt-tab="Theory" data-vt-order="{{ $vt->inTheory ? 0 : 3 }}">
        @include('vatssa.training.theory-panel') {{-- VATSSA: theory, attempts, emails, Moodle sync --}}
        </div>

        <div data-vt-tab="Timeline" data-vt-order="2">
        <div class="card shadow mb-4 {{ $vtNew ? ($vtSwap ? 'order-1 vt-m2' : 'order-2') : '' }}">
            <div class="card-header bg-primary py-3 d-flex flex-row align-items-center justify-content-between">
                <h6 class="m-0 fw-bold text-white">
                    Timeline
                </h6>
            </div>
            @can('comment', [\App\Models\TrainingActivity::class, \App\Models\Training::find($training->id)])
                <form action="{{ route('training.activity.comment') }}" method="POST">
                    @csrf
                    <div class="input-group">
                        <input type="hidden" name="training_id" value="{{ $training->id }}">
                        <input type="hidden" name="update_id" id="activity_update_id" value="">
                        <input type="text" name="comment" id="activity_comment" class="form-control border" placeholder="Your internal comment ..." maxlength="512">
                        <button class="btn btn-outline-primary" id="activity_button" type="submit">Comment</button>
                    </div>
                </form>
            @endcan
            <div class="timeline">
                <ul class="sessions">
                    @foreach($activities as $activity)
                        @can('view', [\App\Models\TrainingActivity::class, \App\Models\Training::find($training->id), $activity->type])
                            <li data-id="{{ $activity->id }}">
                                <div class="time">
                                    @if($activity->type == "STATUS" || $activity->type == "TYPE")
                                        <i class="fas fa-right-left"></i>
                                    @elseif($activity->type == "MENTOR")
                                        @if($activity->new_data)
                                            <i class="fas fa-user-plus"></i>
                                        @elseif($activity->old_data)
                                            <i class="fas fa-user-minus"></i>
                                        @endif
                                    @elseif($activity->type == "PAUSE")
                                        <i class="fas fa-circle-pause"></i>
                                    @elseif($activity->type == "ENDORSEMENT")
                                        <i class="fas fa-check-square"></i>
                                    @elseif($activity->type == "RATING")
                                        <i class="fas fa-list-check"></i>
                                    @elseif($activity->type == "COMMENT")
                                        <i class="fas fa-comment"></i>
                                    @elseif($activity->type == 'PRETRAINING' || $activity->type == 'THEORY' || str_starts_with($activity->type, 'VATSSA_'))
                                        <i class="fas fa-graduation-cap"></i>
                                    @endif

                                    @isset($activity->triggered_by_id)
                                        {{ \App\Models\User::find($activity->triggered_by_id)->name }} —
                                    @endisset

                                    {{ $activity->created_at->toEuropeanDateTime() }}
                                    @can('comment', [\App\Models\TrainingActivity::class, \App\Models\Training::find($training->id)])
                                        @if($activity->type == "COMMENT" && now() <= $activity->created_at->addDays(1) && $activity->triggered_by_id == \Auth::user()->id)
                                            <button class="btn btn-sm float-end" onclick="updateComment({{ $activity->id }}, '{{ $activity->comment }}')"><i class="fas fa-pencil"></i></button>
                                        @endif
                                    @endcan
                                </div>
                                <p>

                                    @if($activity->type == "STATUS")
                                        @if(($activity->new_data == -2 || $activity->new_data == -4) && isset($activity->comment))
                                            Status changed from <span class="badge text-bg-light">{{ \App\Helpers\TrainingStatus::from((int) $activity->old_data)->label() }}</span>
                                        to <span class="badge text-bg-light">{{ \App\Helpers\TrainingStatus::from((int) $activity->new_data)->label() }}</span>
                                        with reason <span class="badge text-bg-light">{{ $activity->comment }}</span>
                                        @else
                                            Status changed from <span class="badge text-bg-light">{{ \App\Helpers\TrainingStatus::from((int) $activity->old_data)->label() }}</span>
                                        to <span class="badge text-bg-light">{{ \App\Helpers\TrainingStatus::from((int) $activity->new_data)->label() }}</span>
                                        @endif
                                    @elseif($activity->type == "TYPE")
                                        Training type changed from <span class="badge text-bg-light">{{ \App\Http\Controllers\TrainingController::$types[$activity->old_data]["text"] }}</span>
                                        to <span class="badge text-bg-light">{{ \App\Http\Controllers\TrainingController::$types[$activity->new_data]["text"] }}</span>
                                    @elseif($activity->type == "MENTOR")
                                        @if($activity->new_data)
                                            <span class="badge text-bg-light">{{ \App\Models\User::find($activity->new_data)->name }}</span> assigned as mentor
                                        @elseif($activity->old_data)
                                        <span class="badge text-bg-light">{{ \App\Models\User::find($activity->old_data)->name }}</span> removed as mentor
                                        @endif
                                    @elseif($activity->type == "PAUSE")
                                        @if($activity->new_data)
                                            Training paused
                                        @else
                                            Training unpaused
                                        @endif
                                    @elseif($activity->type == "ENDORSEMENT")
                                        @if(\App\Models\Endorsement::find($activity->new_data) !== null)
                                            @empty($activity->comment)
                                                <span class="badge text-bg-light">
                                                    {{ str(\App\Models\Endorsement::find($activity->new_data)->type)->lower()->ucfirst() }} endorsement
                                                </span> granted, valid to
                                                <span class="badge text-bg-light">
                                                    @isset(\App\Models\Endorsement::find($activity->new_data)->valid_to)
                                                        {{ \App\Models\Endorsement::find($activity->new_data)->valid_to->toEuropeanDateTime() }}
                                                    @else
                                                        Forever
                                                    @endisset
                                                </span>
                                            @else
                                                <span class="badge text-bg-light">
                                                    {{ str(\App\Models\Endorsement::find($activity->new_data)->type)->lower()->ucfirst() }} endorsement
                                                </span> granted, valid to
                                                <span class="badge text-bg-light">
                                                    @isset(\App\Models\Endorsement::find($activity->new_data)->valid_to)
                                                        {{ \App\Models\Endorsement::find($activity->new_data)->valid_to->toEuropeanDateTime() }}
                                                    @else
                                                        Forever
                                                    @endisset
                                                </span>
                                                for positions:
                                                @foreach(explode(',', $activity->comment) as $p)
                                                    <span class="badge text-bg-light">{{ $p }}</span>
                                                @endforeach
                                            @endempty
                                        @endif
                                    @elseif($activity->type == "RATING")
                                        @isset($activity->rating)
                                            <span class="badge text-bg-light">{{ $activity->rating->name }}</span> part completed
                                        @endisset
                                    @elseif($activity->type == "COMMENT")
                                        {!! nl2br(e($activity->comment)) !!}

                                        @if($activity->created_at != $activity->updated_at)
                                            <span class="text-muted">(edited)</span>
                                        @endif
                                    @elseif($activity->type == "PRETRAINING" || $activity->type == "THEORY")
                                        {{ $activity->type == "THEORY" ? 'Theory' : 'Pre-training' }} marked as
                                        <span class="badge text-bg-light">
                                            @if($activity->new_data)
                                                <i class="fas fa-check"></i>
                                                Completed
                                            @else
                                                <i class="fas fa-xmark"></i>
                                                Not completed
                                            @endif
                                        </span>
                                    @elseif(str_starts_with($activity->type, 'VATSSA_')) {{-- VATSSA: theory stage lines --}}
                                        {{ $activity->comment }}
                                    @endif

                                </p>
                            </li>
                        @endcan
                    @endforeach
                    <li>
                        <div class="time">
                            <i class="fas fa-flag"></i>
                            @isset($training->created_by)
                                {{ \App\Models\User::find($training->created_by)->name }} —
                            @endisset
                            {{ $training->created_at->toEuropeanDateTime() }}
                        </div>
                        <p>
                            Training created
                        </p>
                    </li>
                </ul>
            </div>
        </div>
        </div> {{-- VATSSA: Timeline tab --}}

        @if($soloEndorsementSummary && ! ($vt->on && $vt->inTheory)) {{-- VATSSA: no solo while on theory --}}
            <div data-vt-tab="Solo endorsements" data-vt-order="7">
            <div class="card shadow mb-4 {{ $vtNew ? 'order-2' : '' }}">
                <div class="card-header bg-primary py-3 d-flex flex-row align-items-center justify-content-between">
                    <h6 class="m-0 fw-bold text-white">
                        Solo Endorsements
                    </h6>
                </div>
                <div class="card-body">
                    {{-- A native details element, so the breakdown needs no collapse
                         script and stays keyboard accessible on its own. --}}
                    <details class="solo-endorsements" @if(! $soloEndorsementSummary['collapsed']) open @endif>
                        <summary>
                            Solo days remaining:
                            <span class="{{ $soloEndorsementSummary['left'] === 0 ? 'text-danger' : 'text-success' }}">{{ $soloEndorsementSummary['left'] }}</span>
                            of {{ $soloEndorsementSummary['total'] }}
                        </summary>

                        <div class="mt-3">
                            <div class="text-muted mb-2">
                                Days granted: {{ $soloEndorsementSummary['used'] }}
                            </div>
                            <div class="progress mb-3" role="progressbar" aria-label="Solo days used" aria-valuemin="0" aria-valuemax="{{ $soloEndorsementSummary['total'] }}" aria-valuenow="{{ min($soloEndorsementSummary['used'], $soloEndorsementSummary['total']) }}">
                                <div class="progress-bar {{ $soloEndorsementSummary['percentage_used'] >= 100 ? 'bg-danger' : 'bg-primary' }}" style="width: {{ $soloEndorsementSummary['percentage_used'] }}%;"></div>
                            </div>
                            <small class="text-muted d-block mb-3">{{ $soloEndorsementSummary['percentage_used'] }}% of the allowable {{ $soloEndorsementSummary['total'] }} days used.</small>

                            <div class="table-responsive">
                                <table class="table table-sm table-leftpadded mb-0">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Granted</th>
                                            <th>Expires</th>
                                            <th>Days Granted</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($soloEndorsementSummary['endorsements'] as ['endorsement' => $soloEndorsement, 'days' => $soloDays])
                                            <tr>
                                                <td>{{ $soloEndorsement->valid_from?->toEuropeanDateTime() ?? '—' }}</td>
                                                <td>{{ $soloEndorsement->valid_to?->toEuropeanDateTime() ?? '—' }}</td>
                                                <td>{{ $soloEndorsement->valid_to ? $soloDays : '—' }}</td>
                                                <td>
                                                    @if($soloEndorsement->revoked)
                                                        <span class="badge bg-danger">Revoked</span>
                                                    @elseif($soloEndorsement->expired || $soloEndorsement->valid_to?->isPast())
                                                        <span class="badge bg-warning text-dark">Expired</span>
                                                    @else
                                                        <span class="badge bg-success">Active</span>
                                                    @endif
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </details>
                </div>
            </div>
            </div> {{-- VATSSA: Solo tab --}}
        @endif

        <div data-vt-tab="Application" data-vt-order="8">
        <div class="card shadow mb-4">
            <div class="card-header bg-primary py-3 d-flex flex-row align-items-center justify-content-between">
                <h6 class="m-0 fw-bold text-white">
                    Application
                </h6>
            </div>
            <div class="card-body p-0">
                <div class="card bg-light mb-3">
                    <div class="card-body">

                        @if($training->english_only_training)
                            <i class="fas fa-flag-usa"></i>&nbsp;&nbsp;Requesting training in English only<br>
                        @else
                            <i class="fas fa-flag"></i>&nbsp;&nbsp;Requesting training in local language or English<br>
                        @endif

                        @isset($training->experience)
                            <i class="fas fa-book"></i>&nbsp;&nbsp;{{ $experiences[$training->experience]["text"] }}
                        @endisset

                    </div>
                </div>
            </div>

            <div class="p-4">
                <p class="fw-bold text-primary-emphasis">
                    <i class="fas fa-envelope-open-text"></i>&nbsp;Letter of motivation
                </p>

                @if(empty($training->motivation))
                    <p><i>Not provided / relevant</i></p>
                @else
                    <p>{{ $training->motivation }}</p>
                @endif
            </div>
        </div>
        </div> {{-- VATSSA: Application tab --}}

    </div>

    <div class="{{ $vtNew ? 'vt-src' : '' }} {{ $vtSwap ? 'col-xl-7 order-xl-1 vt-col' : 'col-xl-5' }} col-md-6 col-sm-12 mb-12"> {{-- VATSSA: the wide column past the Theory stage --}}

        @unless($vt->on && $vt->inTheory) {{-- VATSSA: no reports while on theory --}}
        <div data-vt-tab="Training reports" data-vt-order="1">
        <div class="card shadow mb-4 vt-m1">
            <div class="card-header bg-primary py-3 d-flex flex-row align-items-center justify-content-between">

                @if($training->status->isInProgress())
                    <h6 class="m-0 fw-bold text-white">
                @else
                    <h6 class="m-0 mt-1 mb-2 fw-bold text-white">
                @endif
                    Training Reports
                </h6>

                @if(
                    \Auth::user()->can('create', [\App\Models\OneTimeLink::class, $training, \App\Models\OneTimeLink::TRAINING_REPORT_TYPE]) ||
                    \Auth::user()->can('create', [\App\Models\OneTimeLink::class, $training, \App\Models\OneTimeLink::TRAINING_EXAMINATION_TYPE]) ||
                    ($training->status->isInProgress() && (! $vtNew || \Auth::user()->can('create', [\App\Models\TrainingReport::class, $training]) || \Auth::user()->can('create', [\App\Models\TrainingExamination::class, $training]))) {{-- VATSSA: no empty Create menu for the student --}}
                )
                    <div class="dropdown" style="display: inline;">
                        <button class="btn btn-light btn-icon dropdown-toggle {{ $vtNew ? 'vt-cta' : '' }}" type="button" id="dropdownMenuButton" data-bs-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                            <i class="fas fa-plus"></i> Create
                        </button>

                        <div class="dropdown-menu" aria-labelledby="dropdownMenuButton">
                            @can('create', [\App\Models\TrainingReport::class, $training])
                                @if($training->status->isInProgress())
                                    <a class="dropdown-item" href="{{ route('training.report.create', ['training' => $training->id]) }}"><i class="fas fa-file"></i> Training Report</a>
                                @endif
                            @else
                                <a class="dropdown-item disabled" href="#"><i class="fas fa-lock"></i>&nbsp;Training Report</a>
                            @endcan

                            @can('create', [\App\Models\TrainingExamination::class, $training])
                                @if($training->status === \App\Helpers\TrainingStatus::AWAITING_EXAM)
                                    <a class="dropdown-item" href="{{ route('training.examination.create', ['training' => $training->id]) }}"><i class="fas fa-file"></i> Exam Report</a>
                                @endif
                            @else
                                <a class="dropdown-item disabled" href="#"><i class="fas fa-lock"></i>&nbsp;Exam Report</a>
                            @endcan

                            @can('create', [\App\Models\OneTimeLink::class, $training, \App\Models\OneTimeLink::TRAINING_REPORT_TYPE])
                                <button class="dropdown-item" id="getOneTimeLinkReport"><i class="fas fa-link"></i> Report one-time link</button>
                            @endif
                            @can('create', [\App\Models\OneTimeLink::class, $training, \App\Models\OneTimeLink::TRAINING_EXAMINATION_TYPE])
                                <button class="dropdown-item" id="getOneTimeLinkExam"><i class="fas fa-link"></i> Examination one-time link</button>
                            @endif
                        </div>
                    </div>
                @endif
            </div>
            <div class="card-body p-0">

                @can('viewAny', [\App\Models\TrainingReport::class, $training])
                    <div class="accordion" id="reportAccordion">
                        @if ($reportsAndExams->count() == 0)
                            <div class="card-text text-primary p-3">
                                No training reports yet.
                            </div>
                        @else

                            @foreach($reportsAndExams as $reportModel)
                                @if(is_a($reportModel, '\App\Models\TrainingReport'))
                                    <x-training.training-report :report="$reportModel" />
                                @else
                                    <x-training.exam-report :report="$reportModel" />
                                @endif
                            @endforeach
                        @endif
                    </div>
                @else
                    <div class="card-text text-primary p-3">
                        You don't have access to see the training reports.
                    </div>
                @endcan

            </div>
        </div>
        </div> {{-- VATSSA: Training reports tab --}}
        @endunless {{-- VATSSA --}}

        @if(! $vtViewer || \App\Models\TrainingInterest::where('training_id', $training->id)->whereNull('confirmed_at')->where('expired', \App\Helpers\InterestStatus::NOT_EXPIRED)->where('deadline', '>', now())->exists()) {{-- VATSSA: for the mentor only while a check waits for an answer --}}
        <div data-vt-tab="Interest confirmations" data-vt-order="5">
        <div class="card shadow mb-4">
            <div class="card-header bg-primary py-3 d-flex flex-row align-items-center justify-content-between">
                <h6 class="m-0 fw-bold text-white">
                    Training Interest Confirmations
                </h6>
            </div>
            <div class="card-body {{ $trainingInterests->count() == 0 ? '' : 'p-0' }}">

                @if($trainingInterests->count() == 0)
                    <p class="mb-0">No confirmation history</p>
                @else
                    <div class="table-responsive">
                        <table class="table table-sm table-leftpadded mb-0" width="100%" cellspacing="0">
                            <thead class="table-light">
                                <tr>
                                    <th>Interest sent</th>
                                    <th>Confirmation Deadline</th>
                                    <th>Interest confirmed</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($trainingInterests as $interest)
                                <tr>
                                    <td>
                                        {{ $interest->created_at->toEuropeanDate() }}
                                    </td>
                                    <td>
                                        {{ $interest->deadline->toEuropeanDate() }}
                                    </td>
                                    <td>
                                        @if($interest->confirmed_at)
                                            <i class="fas fa-check text-success"></i>&nbsp;{{ $interest->confirmed_at->toEuropeanDate() }}
                                        @elseif($interest->expired)
                                            @if($interest->expired == 1)
                                                <i class="fas fa-times text-warning"></i>&nbsp;Invalidated
                                            @else
                                                <i class="fas fa-times text-danger"></i>&nbsp;Not confirmed
                                            @endif
                                        @else
                                            <i class="fas fa-hourglass text-warning"></i>&nbsp;Awaiting confirmation
                                        @endif

                                    </td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

            </div>
        </div>

        </div> {{-- VATSSA: Interest tab --}}
        @endif {{-- VATSSA: interest confirmations --}}

        @if($vtOwn)<div data-vt-tab="Emails" data-vt-order="6" data-vt-badge="{{ $vtJourney['emails']->count() ?: '' }}">@include('vatssa.training.my-emails', ['emails' => $vtJourney['emails']])</div>@endif {{-- VATSSA: emails sent to the student --}}

        @if(\App\Services\VatssaTheoryStage::on()) {{-- VATSSA: this training's mentor requests instead of upstream tasks --}}
            {{-- A Tasks tab for everyone, staff included: every request on the training, open and closed (Daniël, 22 Dec).
                 Staff still act on the open ones under Action needed. --}}
            @if($vtNew)
                <div data-vt-tab="Tasks" data-vt-order="4" data-vt-badge="{{ $vt->openRequests->count() ?: '' }}">
                    @include('vatssa.training.requests-card')
                </div>
            @else
            @unless($vt->barShown) @include('vatssa.training.requests-card') @endunless {{-- staff see Action needed in the staff bar --}}
            @endif
        @else
        <div class="card shadow mb-4">
            <div class="card-header bg-primary py-3 d-flex flex-row align-items-center justify-content-between">
                <h6 class="m-0 fw-bold text-white">
                    Related Tasks
                </h6>
            </div>
            <div class="card-body {{ $relatedTasks->count() == 0 ? '' : 'p-0' }}">

                @if($relatedTasks->count() == 0)
                    <p class="mb-0">No related task history</p>
                @else
                    <div class="table-responsive">
                        <table class="table table-sm table-leftpadded mb-0" width="100%" cellspacing="0">
                            <thead class="table-light">
                                <tr>
                                    <th>Task</th>
                                    <th>Creator</th>
                                    <th>Assignee</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($relatedTasks as $task)
                                <tr>
                                    <td>
                                        <i class="fas {{ $task->type()->getIcon() }}" data-bs-toggle="tooltip" data-bs-placement="top"></i>
                                        {{ $task->type()->getText($task) }}
                                    </td>
                                    <td>
                                        {{ $task->creator->name }}
                                    </td>
                                    <td>
                                        {{ $task->assignee->name }}
                                    </td>
                                    <td>
                                        @if($task->status == \App\Helpers\TaskStatus::COMPLETED)
                                            <i class="fas fa-check text-success"></i>
                                        @elseif($task->status == \App\Helpers\TaskStatus::DECLINED)
                                            <i class="fas fa-times text-danger"></i>
                                        @elseif($task->status == \App\Helpers\TaskStatus::PENDING)
                                            <i class="fas fa-hourglass text-warning"></i>
                                        @endif

                                        @if($task->status == \App\Helpers\TaskStatus::COMPLETED || $task->status == \App\Helpers\TaskStatus::DECLINED)
                                            <span class="text-muted" title="{{ $task->closed_at->toEuropeanDateTime() }}">{{ $task->closed_at->diffForHumans() }}</span>
                                        @else
                                            <span class="text-muted" title="{{ $task->created_at->toEuropeanDateTime() }}">{{ $task->created_at->diffForHumans() }}</span>
                                        @endif

                                    </td>
                                </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

            </div>
        </div>
        @endif {{-- VATSSA --}}

    </div>
</div>

@foreach($requestTypes as $requestType)
    @if($requestType->allowNonVatsimRatings() == true || ($requestType->allowNonVatsimRatings() == false && $training->hasVatsimRatings() == true))
        @include('training.parts.taskmodal', ['requestType' => $requestType, 'training' => $training])
    @endif
@endforeach

@if($vtNew)
<script>
(function () {
    // VATSSA (4 Dec): one tab per section. Order: Training reports, Timeline, Theory, Requests, Interest, Emails, Solo,
    // Application (Theory first while in the Theory stage). The last tab chosen is remembered for this training.
    var box = document.getElementById('vtTabBox');
    if (!box) { return; }
    var nav = box.querySelector('.vt-tabnav'), body = box.querySelector('.vt-tabbody'), key = 'vt.tab.' + box.dataset.training;
    var items = Array.prototype.slice.call(document.querySelectorAll('.vt-src [data-vt-tab]'))
        .sort(function (a, b) { return Number(a.dataset.vtOrder) - Number(b.dataset.vtOrder); });
    items.forEach(function (el, i) {
        body.appendChild(el);
        var b = document.createElement('button');
        b.type = 'button'; b.setAttribute('role', 'tab'); b.textContent = el.dataset.vtTab;
        if (el.dataset.vtBadge) { var n = document.createElement('i'); n.textContent = el.dataset.vtBadge; b.appendChild(n); }
        b.addEventListener('click', function () { show(i); });
        nav.appendChild(b);
    });
    function show(i) {
        items.forEach(function (el, j) { el.hidden = j !== i; nav.children[j].classList.toggle('active', j === i); nav.children[j].setAttribute('aria-selected', j === i); });
        try { sessionStorage.setItem(key, items[i].dataset.vtTab); } catch (e) {}
    }
    window.vtShowTab = function (name) {
        var i = items.findIndex(function (el) { return el.dataset.vtTab === name; });
        if (i >= 0) { show(i); }
        return i >= 0;
    };
    var start = 0;
    try { var saved = sessionStorage.getItem(key); items.forEach(function (el, j) { if (el.dataset.vtTab === saved) { start = j; } }); } catch (e) {}
    if (items.length) { show(start); } else { box.hidden = true; }
    // The Create shortcut's one-time links press the Training reports tab's own buttons (their scripts listen by id).
    document.addEventListener('click', function (e) {
        var b = e.target.closest('[data-vt-click]');
        if (b) { var t = document.querySelector(b.dataset.vtClick); if (t) { t.click(); } }
    });
    // Add comment: open the Timeline tab and put the cursor in the comment box.
    document.addEventListener('click', function (e) {
        if (!e.target.closest('[data-vt-comment]')) { return; }
        window.vtShowTab('Timeline');
        box.scrollIntoView({ behavior: 'smooth', block: 'start' });
        var input = document.getElementById('activity_comment');
        if (input) { setTimeout(function () { input.focus(); }, 350); }
    });
})();
</script>
@endif

@if($showCompletionControl)
    @can('update', $training)
        @if($canCompletePartially)
            @include('training.parts.completepartmodal', ['training' => $training, 'completablePart' => $completablePart, 'otherOutstandingRatings' => $otherOutstandingRatings, 'upgradeRequestedForPart' => $upgradeRequestedForPart])
        @endif
        @include('training.parts.completetrainingmodal', ['training' => $training, 'outstandingRatings' => $outstandingRatings, 'outstandingEndorsementRatings' => $outstandingEndorsementRatings])
    @endcan
@endif

@endsection

@section('js')

    <!-- One Time Links -->
    <script>

        // Generate a one time report link
        var getOneTimeLinkReport = document.getElementById('getOneTimeLinkReport')
        if(getOneTimeLinkReport){
            getOneTimeLinkReport.addEventListener('click', async function (event) {
                event.preventDefault();
                event.target.disabled = true
                let route = await getOneTimeLink('{!! \App\Models\OneTimeLink::TRAINING_REPORT_TYPE !!}');
                event.target.disabled = false

                document.getElementById('otl-alert').style.display = "block";
                document.getElementById('otl-type').innerHTML = "Training Report one-time link";
                document.getElementById('otl-link').href = route
                document.getElementById('otl-link').innerHTML = route
                document.getElementById('otl-link-copy-btn').onclick = function(){navigator.clipboard.writeText(route)}
            });
        }


        // Generate a one time exam report link
        var getOneTimeLinkExam = document.getElementById('getOneTimeLinkExam')
        if(getOneTimeLinkExam){
            getOneTimeLinkExam.addEventListener('click', async function (event) {
                event.preventDefault();
                event.target.disabled = true
                let route = await getOneTimeLink('{!! \App\Models\OneTimeLink::TRAINING_EXAMINATION_TYPE !!}');
                event.target.disabled = false

                document.getElementById('otl-alert').style.display = "block";
                document.getElementById('otl-type').innerHTML = "Examination Report";
                document.getElementById('otl-link').href = route
                document.getElementById('otl-link').innerHTML = route
                document.getElementById('otl-link-copy-btn').onclick = function(){navigator.clipboard.writeText(route)}
            });
        }

        async function getOneTimeLink(type) {
            return '{!! env('APP_URL') !!}' + '/training/onetime/' + await getOneTimeLinkKey(type);
        }

        async function getOneTimeLinkKey(type) {
            let key;

            const response = await fetch('{{ route('training.onetimelink.store', ['training' => $training]) }}', {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': '{!! csrf_token() !!}',
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                },
                body: JSON.stringify({ type }),
            })
            .then(response => {
                if (response.ok) {
                    return response.json();
                } else {
                    console.error(response);
                    alert('An error occurred while trying to generate the one-time link.');
                }
            })
            .catch(error => {
                console.error(error);
                alert('An error occurred while trying to generate the one-time link.');
            })

            return response.key;
        }

        function updateComment(id, oldText){
            const commentInput = document.getElementById('activity_comment')

            document.getElementById('activity_update_id').value = id
            commentInput.value = oldText
            document.getElementById('activity_button').innerHTML = 'Update'

            // Flash the comment field to show it's now holding the comment
            // being edited. The colour lives in .flash-highlight so it follows
            // the active theme; setting it inline here would stick around and
            // override the themed background.
            commentInput.classList.remove('flash-highlight')
            void commentInput.offsetWidth // reflow, so a repeat edit restarts the animation
            commentInput.classList.add('flash-highlight')
            commentInput.addEventListener('animationend', function(){
                commentInput.classList.remove('flash-highlight')
            }, { once: true })
        }

    </script>

    <!-- Training report accordian -->
    <script>
        document.addEventListener("DOMContentLoaded", function () {
            // Add minus icon for collapse element which is open by default
            var showCollapses = document.querySelectorAll(".collapse.show");
            showCollapses.forEach(function(collapse) {
                var cardHeader = collapse.previousElementSibling;
                var icon = cardHeader.querySelector(".fas");
                if (icon) {
                    icon.classList.add("fa-chevron-down");
                    icon.classList.remove("fa-chevron-right");
                }
            });

            // Toggle plus minus icon on show hide of collapse element
            var collapses = document.querySelectorAll(".collapse");
            collapses.forEach(function(collapse) {
                collapse.addEventListener('show.bs.collapse', function() {
                    var cardHeader = collapse.previousElementSibling;
                    var icon = cardHeader.querySelector(".fas");
                    if (icon) {
                        icon.classList.remove("fa-chevron-right");
                        icon.classList.add("fa-chevron-down");
                    }
                });

                collapse.addEventListener('hide.bs.collapse', function() {
                    var cardHeader = collapse.previousElementSibling;
                    var icon = cardHeader.querySelector(".fas");
                    if (icon) {
                        icon.classList.remove("fa-chevron-down");
                        icon.classList.add("fa-chevron-right");
                    }
                });
            });

            // Closure reason input
            var trainingStateSelect = document.querySelector('#trainingStateSelect');
            if(trainingStateSelect){
                toggleClosureReasonField(document.querySelector('#trainingStateSelect').value);

                var trainingStateSelect = document.querySelector('#trainingStateSelect');
                if (trainingStateSelect) {
                    trainingStateSelect.addEventListener('change', function () {
                        toggleClosureReasonField(trainingStateSelect.value);
                    });
                }

                function toggleClosureReasonField(val) {
                    var closedReasonInput = document.querySelector('#closedReasonInput');
                    if (closedReasonInput) {
                        if (val == -2) {
                            closedReasonInput.style.display = 'block';
                        } else {
                            closedReasonInput.style.display = 'none';
                        }
                    }
                }
            }

            var markdownContentLinks = document.querySelectorAll("#markdown-content p a, #markdown-improve p a");
            markdownContentLinks.forEach(function(link) {
                link.setAttribute('target', '_blank');
            });
        });
    </script>

    <!-- Spinner on submission -->
    <script>
        function handleSubmit(event) {
            event.preventDefault();
            document.querySelector('.submit-spinner').style.display = 'inherit';
            event.target.disabled = true;
            event.target.closest('form').submit();
        }
    </script>
@endsection
