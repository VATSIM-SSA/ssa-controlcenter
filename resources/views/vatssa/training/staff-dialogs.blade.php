{{-- VATSSA theory stage: the dialogs the staff bar opens. There is no status picker: each allowed move is its own
     button and dialog. Status and mentor changes go through upstream's details form, which saves status, pause and
     mentors together, so each dialog sends the values it does not change (_keep-state). Open one from a link with
     ?vt=<dialog id>; Open requests uses ?vt=vtMove and ?vt=vtAssign. --}}
@php use App\Helpers\TrainingStatus; @endphp

@if($vt->can->update)
    {{-- One dialog per status button (VatssaTheoryStage::statusActions). --}}
    @foreach($saActions as $a)
        <x-vatssa.action-modal :id="'vtStatus' . $a['key']" :icon="$a['icon']" :tone="['success' => '#1f9d55', 'danger' => '#d64545', 'warning' => '#c98a00'][$a['tone']] ?? '#0197b0'"
            :title="$a['label']" :submit="$a['label']" :submitClass="'btn-' . $a['tone']" :action="route('training.update.details', $training->id)" :description="$a['text']">
            @method('PATCH')
            @include('vatssa.training._keep-state', ['withMentors' => ! $training->status->isClosed()])
            <input type="hidden" name="status" value="{{ $a['to']->value }}">
            @if($a['to'] === TrainingStatus::CLOSED_BY_STAFF)
                <label class="form-label fw-semibold" for="vtCloseReason">Reason the student will see</label>
                <input type="text" class="form-control" id="vtCloseReason" name="closed_reason" maxlength="65" required placeholder="For example: no reply for 30 days">
            @endif
        </x-vatssa.action-modal>
    @endforeach

    @if($saOpen && $saFreeMentors->isNotEmpty()) {{-- a closed training has no mentor to change --}}
        @php $sdCurrent = $training->mentors->pluck('name')->implode(', '); @endphp
        <x-vatssa.action-modal id="vtAssign" icon="fa-user-plus" tone="#1f9d55" :title="$sdCurrent ? 'Change mentor' : 'Assign mentor'" :submit="$sdCurrent ? 'Change mentor' : 'Assign mentor'" submitClass="btn-success" :action="route('training.update.details', $training->id)"
            :description="($sdCurrent ? $sdCurrent . ' is taken off and the new mentor takes over straight away. ' : '') . 'A training has one mentor; the student gets an email naming them.'
                . ($training->status === TrainingStatus::PRE_TRAINING ? ' The training leaves the waiting list and moves to Active training.' : '')
                . ($training->status === TrainingStatus::AWAITING_EXAM ? ' The training goes back to Active training and is no longer marked ready for the exam: the new mentor marks it ready again.' : '')
                . ($vt->meta->mentor_lost_at ? ' The training leaves the priority list.' : '')">
            @method('PATCH')
            @include('vatssa.training._keep-state', ['withMentors' => false])
            <input type="hidden" name="status" value="{{ $training->status->value }}">
            <label class="form-label fw-semibold" for="vtAssignWho">Mentor</label>
            <select class="form-select" id="vtAssignWho" name="mentors[]" required>
                <option value="">Choose a mentor</option>
                @foreach($saFreeMentors as $m)<option value="{{ $m->id }}">{{ $m->name }}</option>@endforeach
            </select>
        </x-vatssa.action-modal>
    @endif

    @if($saOpen && $training->mentors->isNotEmpty())
        <x-vatssa.action-modal id="vtMentorLost" icon="fa-user-slash" tone="#d64545" submitClass="btn-danger" :action="route('vatssa.training.mentor-lost', $training->id)"
            :description="\App\Services\VatssaPipelines::inTraining($training) ? 'The mentor is taken off this training and emailed. The student is emailed too and goes on the ' . $vt->pipeline . ' priority list ' . ($vt->paused ? 'when the pause ends' : 'today') . ', ahead of everyone on the waiting list.' . ($training->status === TrainingStatus::AWAITING_EXAM ? ' The training goes back to Active training and is no longer marked ready for the exam.' : '') : 'The mentor is taken off this training and emailed.'"
            :title="\App\Services\VatssaPipelines::inTraining($training) ? 'Mentor lost' : 'Remove mentor'" :submit="\App\Services\VatssaPipelines::inTraining($training) ? 'Mentor lost' : 'Remove mentor'">
            @foreach($training->mentors as $m)<input type="hidden" name="mentors[]" value="{{ $m->id }}">@endforeach
            <div class="current mb-3">Mentor: <strong>{{ $training->mentors->pluck('name')->implode(', ') }}</strong></div>
            <label class="form-label fw-semibold" for="vtLostReason">Why</label>
            <select class="form-select mb-2" id="vtLostReason" name="reason" required onchange="document.getElementById('vtLostNoteWrap').style.display=this.value==='other'?'':'none'">
                <option value="left">Mentor left the training team</option>
                <option value="stepped_down">Mentor stepped down from this student</option>
                <option value="student_asked">Student asked for a new mentor</option>
                <option value="other">Other</option>
            </select>
            <div id="vtLostNoteWrap" style="display: none"><input type="text" class="form-control" name="note" maxlength="300" placeholder="What happened"></div>
            <div class="form-text">"Student asked for a new mentor": agree it with the ATC Training Manager first.</div>
        </x-vatssa.action-modal>
    @endif
@endif

@if($vt->can->update && $training->mentors->isNotEmpty() && \App\Services\VatssaPipelines::inTraining($training))
    <x-vatssa.action-modal id="vtInterest" icon="fa-envelope-circle-check" title="Check activity" submit="Send" :action="route('vatssa.training.interest', $training->id)"
        description="For a student who seems to have gone quiet. {{ $training->user->first_name }} gets an email asking them to confirm they want to continue (Do you want to continue your training?), with a reminder a week before the deadline. Not answered within 14 days, the training closes and the mentor is released. It cannot be sent again until they answer.">
    </x-vatssa.action-modal>
@endif

@if($saWaiting && $vt->can->queue)
    @if($saPriority)
        <x-vatssa.action-modal id="vtUnprioritise" icon="fa-arrow-down" tone="#6c757d" title="Back to the waiting list" submit="Move back" submitClass="btn-secondary" :action="route('vatssa.training.priority', $training->id)"
            description="The training leaves the priority list and takes its normal place on the waiting list again, by queue date.">
            <input type="hidden" name="action" value="remove">
        </x-vatssa.action-modal>
    @else
        <x-vatssa.action-modal id="vtPrioritise" icon="fa-bolt" tone="#d64545" title="Move to the priority list" submit="Move to priority" submitClass="btn-danger" :action="route('vatssa.training.priority', $training->id)"
            description="The training goes on the {{ $vt->pipeline }} priority list, ahead of everyone on the waiting list. The priority list goes in the order people joined it.">
            <input type="hidden" name="action" value="add">
            <label class="form-label fw-semibold" for="vtPrioReason">Why</label>
            <input type="text" class="form-control" id="vtPrioReason" name="reason" maxlength="300" required placeholder="For example: lost their mentor in an earlier training">
        </x-vatssa.action-modal>
    @endif
@endif

@if($saWaiting && ! $saPriority && $vt->can->queue)
    @php
        $sdList = \App\Services\VatssaPipelines::waitingList($vt->pipeline);
        $sdIndex = $sdList->search(fn ($t) => $t->id === $training->id);
    @endphp
    <x-vatssa.action-modal id="vtMove" icon="fa-up-down" title="Move in the waiting list" submit="Move" :action="route('vatssa.training.queue-date', $training->id)"
        description="The {{ $vt->pipeline }} waiting list is in queue-date order. Pick where {{ $training->user->first_name }} should go; CC changes the queue date to match and keeps the old one.">
        <input type="hidden" name="mode" id="vtMoveMode" value="before">
        <div class="list-group mb-3" style="max-height: 18rem; overflow-y: auto">
            @foreach($sdList as $i => $t)
                @if($t->id === $training->id)
                    <div class="list-group-item list-group-item-primary small"><strong>#{{ $i + 1 }} {{ $t->user->name }}</strong> (now) <span class="vt-muted">{{ $t->vatssa_since->toEuropeanDate() }}</span></div>
                @elseif($sdIndex !== false && $i === $sdIndex + 1) {{-- ahead of the next one is where it already is --}}
                    <div class="list-group-item small vt-muted">#{{ $i + 1 }} {{ $t->user->name }} <span>{{ $t->vatssa_since->toEuropeanDate() }}</span> · already behind {{ $training->user->first_name }}</div>
                @else
                    <label class="list-group-item d-flex gap-2 align-items-center small">
                        <input class="form-check-input m-0" type="radio" name="before" value="{{ $t->id }}" onchange="document.getElementById('vtMoveMode').value='before'">
                        <span>Put ahead of <strong>#{{ $i + 1 }} {{ $t->user->name }}</strong> <span class="vt-muted">{{ $t->vatssa_since->toEuropeanDate() }}</span></span>
                    </label>
                @endif
            @endforeach
            <label class="list-group-item d-flex gap-2 align-items-center small">
                <input class="form-check-input m-0" type="radio" name="before" value="" onchange="document.getElementById('vtMoveMode').value='end'">
                <span>Put at the end of the list</span>
            </label>
        </div>
        <label class="form-label fw-semibold" for="vtMoveReason">Reason</label>
        <textarea class="form-control" id="vtMoveReason" name="reason" rows="2" maxlength="500" required placeholder="For example: reopened after a staff mistake, keeps their old place"></textarea>
        @include('vatssa.training._queue-history')
    </x-vatssa.action-modal>
@endif

<script>
document.addEventListener('DOMContentLoaded', function () {
    var id = new URLSearchParams(location.search).get('vt');
    var el = id && /^vt[A-Za-z]+$/.test(id) ? document.getElementById(id) : null;
    if (id) { history.replaceState(null, '', location.pathname); } // so saving does not reopen it
    if (el && window.bootstrap) { bootstrap.Modal.getOrCreateInstance(el).show(); }
});
</script>
