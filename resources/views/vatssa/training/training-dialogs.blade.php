{{-- VATSSA: included in the training page header. While the theory stage is off it shows the header buttons
     (the hand-set theory mark, Pause or Resume, the flags); while it is on, the staff bar has those buttons and this only
     carries the theory and pause dialogs both open. Reads $vt from the training.show composer. --}}
@include('vatssa.theory._style')
@php $tdOpen = $training->status->isOpen(); @endphp

@if(! $vt->on)
    @if($tdOpen)
        @include('vatssa.training.theory-mark')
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
            description="The override is removed and the theory goes back to what the exam results say. If the student has not passed the exam, the training returns to the Theory stage and leaves the waiting list (its queue date is kept for if it comes back).">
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

