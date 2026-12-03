{{-- VATSSA: included in the training page header. While the theory stage is off it shows the header buttons
     (the hand-set theory mark, Pause or Resume, the flags); while it is on, the staff bar has those buttons and this only
     carries the theory and pause dialogs both open. Reads $vt from the training.show composer. --}}
@include('vatssa.theory._style')
@php $tdOpen = $training->status->isOpen(); @endphp

@if(! $vt->on)
    @if($tdOpen)
        @include('vatssa.training.theory-mark')
        @if($vt->can->update)
            <button type="button" class="btn btn-outline-secondary" data-bs-toggle="modal" data-bs-target="{{ $vt->paused ? '#vtResume' : '#vtPause' }}"><i class="fas {{ $vt->paused ? 'fa-play' : 'fa-pause' }}"></i> {{ $vt->paused ? 'Resume' : 'Pause' }}</button>
        @endif
    @endif
    @include('vatssa.training.flag-buttons')
@endif

@if($tdOpen && $vt->can->override)
    @php $tdExamNames = $vt->exams->map(fn ($e) => $e->rating->name)->implode(', ') ?: 'this'; @endphp
    <x-vatssa.action-modal id="vtOverride" icon="fa-forward" title="Pass the theory by override" submit="Pass by override" :action="route('vatssa.training.theory', $training->id)"
        :description="'Counts as a pass of the ' . $tdExamNames . ' theory, now and for any later training. The training moves to Pre-training and joins the waiting list for a mentor today. The student gets the theory complete email.'">
        <input type="hidden" name="state" value="overridden">
        <input type="hidden" name="scope" value="permanent">
        <label class="form-label fw-semibold" for="vtOverrideReason">Reason</label>
        <textarea class="form-control" id="vtOverrideReason" name="reason" rows="2" maxlength="500" required placeholder="For example: passed the S2 exam at VATEUD in 2025"></textarea>
    </x-vatssa.action-modal>

    <x-vatssa.action-modal id="vtNotRequired" icon="fa-ban" tone="#6c757d" title="Mark theory not required" submit="Mark not required" submitClass="btn-secondary" :action="route('vatssa.training.theory', $training->id)"
        description="Use this for a training whose ratings have no theory exam. It joins the waiting list for a mentor today.">
        <input type="hidden" name="state" value="not_required">
        <label class="form-label fw-semibold" for="vtNrReason">Reason</label>
        <textarea class="form-control" id="vtNrReason" name="reason" rows="2" maxlength="500" required></textarea>
    </x-vatssa.action-modal>

    @if($vt->meta->isManual())
        <x-vatssa.action-modal id="vtClear" icon="fa-rotate-left" tone="#d64545" :title="$vt->inTheory ? 'Undo the override' : 'Back to the Theory stage'" :submit="$vt->inTheory ? 'Undo the override' : 'Back to the Theory stage'" submitClass="btn-danger" :action="route('vatssa.training.theory', $training->id)"
            description="The override is removed and the theory goes back to what the exam results say. If the student has not passed the exam, the training returns to the Theory stage and leaves the waiting list. Its queue date is not kept: when the student passes, the day they passed becomes their queue date, as for everyone else.">
            <input type="hidden" name="state" value="clear">
            <div class="current">Now: <strong>{{ \App\Models\VatssaTrainingMeta::label($vt->meta->theory_state) }}</strong>@if($vt->meta->theory_state_reason): {{ $vt->meta->theory_state_reason }}@endif</div>
        </x-vatssa.action-modal>
    @endif

    @if($vt->exams->isNotEmpty())
        <x-vatssa.action-modal id="vtAttempts" icon="fa-plus" title="Grant extra attempts" submit="Grant attempts" :action="route('vatssa.training.attempts', $training->id)"
            description="Raises the student's attempt limit in Moodle at once. There are still 24 hours between attempts. The student gets an email.">
            <div class="row g-2 mb-3">
                <div class="col-7"><label class="form-label fw-semibold">Exam</label>
                    <select name="rating_id" class="form-select">@foreach($vt->exams as $e)<option value="{{ $e->rating_id }}">{{ $e->rating->name }}</option>@endforeach</select></div>
                <div class="col-5"><label class="form-label fw-semibold">How many</label>
                    <select name="count" class="form-select">@for($n = 1; $n <= 5; $n++)<option value="{{ $n }}">{{ $n }}</option>@endfor</select></div>
            </div>
            <label class="form-label fw-semibold" for="vtAttemptsReason">Reason</label>
            <textarea class="form-control" id="vtAttemptsReason" name="reason" rows="2" maxlength="500" required></textarea>
        </x-vatssa.action-modal>
    @endif

    <x-vatssa.action-modal id="vtDiscord" icon="fa-users-slash" tone="#5865f2" title="Waive the Discord requirement" submit="Waive Discord requirement" submitClass="btn-warning" :action="route('vatssa.training.requirement', $training->id)"
        description="This training is no longer closed when the student leaves or is not on the VATSSA Discord. Use it only when they cannot join for a reason you accept.">
        <input type="hidden" name="what" value="discord">
        <label class="form-label fw-semibold" for="vtDiscordReason">Reason</label>
        <textarea class="form-control" id="vtDiscordReason" name="reason" rows="2" maxlength="500" required></textarea>
    </x-vatssa.action-modal>

    <x-vatssa.action-modal id="vtMoodle" icon="fa-school-circle-xmark" tone="#c98a00" title="Waive Moodle" submit="Waive Moodle" submitClass="btn-warning" :action="route('vatssa.training.requirement', $training->id)"
        description="CC stops trying to find or enrol a Moodle account for this training. Theory then needs an override or Not required.">
        <input type="hidden" name="what" value="moodle">
        <label class="form-label fw-semibold" for="vtMoodleReason">Reason</label>
        <textarea class="form-control" id="vtMoodleReason" name="reason" rows="2" maxlength="500" required></textarea>
    </x-vatssa.action-modal>

    <x-vatssa.action-modal id="vtLink" icon="fa-link" title="Link a Moodle account" submit="Link and enrol" :action="route('vatssa.training.moodle-link', $training->id)"
        description="Only for an account whose Moodle username is not {{ $training->user_id }}. CC enrols that account straight away.">
        <label class="form-label fw-semibold" for="vtLinkId">Moodle user id</label>
        <input type="number" class="form-control" id="vtLinkId" name="moodle_user_id" min="1" required>
        <div class="form-text">In Moodle, open the user's profile: the id is in the address bar.</div>
    </x-vatssa.action-modal>

    {{-- With the stage on, the staff bar's Move in the waiting list replaces this. --}}
    @if(! $vt->on && $vt->can->queue)
        <x-vatssa.action-modal id="vtQueue" icon="fa-calendar-day" title="Change the queue date" submit="Change the date" :action="route('vatssa.training.queue-date', $training->id)"
            description="The waiting list is ordered by this date. The old date is kept, so it can be put back.">
            <input type="hidden" name="mode" value="date">
            <div class="current mb-3">Now: <strong>{{ $vt->meta->queue_date?->toEuropeanDate() ?? 'not on the waiting list yet' }}</strong></div>
            <label class="form-label fw-semibold" for="vtQueueDate">New date</label>
            <input type="date" class="form-control mb-3" id="vtQueueDate" name="date" value="{{ $vt->meta->queue_date?->format('Y-m-d') }}" required>
            <label class="form-label fw-semibold" for="vtQueueReason">Reason</label>
            <textarea class="form-control" id="vtQueueReason" name="reason" rows="2" maxlength="500" required placeholder="For example: reopened after a staff mistake"></textarea>
            @include('vatssa.training._queue-history')
        </x-vatssa.action-modal>
    @endif
@endif

@if(\App\Services\VatssaPipelines::inTraining($training) && $vt->can->update)
    @if($vt->paused)
        <x-vatssa.action-modal id="vtResume" icon="fa-play" tone="#1f9d55" title="Resume training" submit="Resume now" submitClass="btn-success" :action="route('vatssa.training.resume', $training->id)"
            description="The pause ends now and the student gets the training resumed email.">
            @if($vt->meta->paused_until)<div class="current">Paused until <strong>{{ $vt->meta->paused_until->toEuropeanDate() }}</strong>: {{ $vt->meta->pause_reason }}</div>@endif
        </x-vatssa.action-modal>
    @elseif(app(\App\Services\VatssaPause::class)->whyNot($training) === null)
        @php
            // An open leave request fills in this dialog, and pausing completes it.
            $paLeave = \App\Models\VatssaRequest::openLeave($training);
            $paChoice = $paLeave?->mentorChoice();
        @endphp
        <x-vatssa.action-modal id="vtPause" icon="fa-pause" tone="#6c757d" title="Pause training" submit="Pause" submitClass="btn-secondary" :action="route('vatssa.training.pause', $training->id)"
            description="A leave of absence, for as long as needed. It resumes by itself on the end date, and the student is emailed both times. Any solo endorsement the student holds ends now.">
            @if($paLeave)<div class="current mb-3">This completes the leave request from <strong>{{ $paLeave->creator?->name ?? 'Control Center' }}</strong>.</div>@endif
            <label class="form-label fw-semibold" for="vtPauseUntil">Until</label>
            <div class="d-flex flex-wrap gap-2 mb-2">
                @foreach([7 => '1 week', 14 => '2 weeks', 30 => '1 month', 60 => '2 months'] as $days => $label)
                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="document.getElementById('vtPauseUntil').value='{{ now()->addDays($days)->format('Y-m-d') }}'">{{ $label }}</button>
                @endforeach
            </div>
            <input type="date" class="form-control mb-3" id="vtPauseUntil" name="until" value="{{ $paLeave?->until?->isFuture() ? $paLeave->until->format('Y-m-d') : '' }}" min="{{ now()->addDay()->format('Y-m-d') }}" required>
            <label class="form-label fw-semibold" for="vtPauseReason">Reason</label>
            <textarea class="form-control" id="vtPauseReason" name="reason" rows="2" maxlength="500" required>{{ mb_substr((string) $paLeave?->message, 0, 500) }}</textarea>
            @if($training->mentors->isNotEmpty() && $paChoice !== null)
                <div class="small mt-3"><i class="fas fa-user"></i> The mentor chose to <strong>{{ $paChoice ? 'be released' : 'stay' }}</strong>.</div>
            @elseif($training->mentors->isNotEmpty())
                <label class="form-label fw-semibold mt-3">The mentor, {{ $training->mentors->pluck('name')->implode(', ') }}</label>
                <div class="form-check"><input class="form-check-input" type="radio" name="mentor" value="keep" id="vtPauseKeep" checked>
                    <label class="form-check-label" for="vtPauseKeep">Keep the mentor <span class="vt-muted small d-block">They are emailed that the student is paused, and again when it resumes.</span></label></div>
                <div class="form-check"><input class="form-check-input" type="radio" name="mentor" value="remove" id="vtPauseRemove">
                    <label class="form-check-label" for="vtPauseRemove">Release the mentor <span class="vt-muted small d-block">They are emailed and freed for another student. The training joins the priority list on the day the pause ends.</span></label></div>
            @endif
        </x-vatssa.action-modal>
    @elseif($training->status === \App\Helpers\TrainingStatus::AWAITING_EXAM)
        {{-- Refused on purpose (2 Dec): staff undo the exam booking themselves, so it is not forgotten. --}}
        <div class="modal fade vt-modal text-start" id="vtPause" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" style="--vt-tone: #6c757d"><span class="icon"><i class="fas fa-pause"></i></span>Pause training</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="mb-2"><strong>A training in Awaiting exam cannot be paused.</strong></p>
                    <ol class="mb-0 small">
                        <li>Cancel the CPT with Events and the examiner.</li>
                        <li>Press <strong>Mark not ready for exam</strong>.</li>
                        <li>Then pause it.</li>
                    </ol>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Understood</button></div>
            </div></div>
        </div>
    @endif
@endif
