{{-- VATSSA: for those without the staff bar. A student sees only what they asked for themselves, never staff or mentor
     requests; a mentor or coordinator sees them all: this training's requests and tasks,
     with upstream's older tasks, newest first. A done Rating upgrade writes a
     completed upstream task (for the roster sync); that task is not listed twice. Reads $vt and upstream's $relatedTasks. --}}
@php
    $rcHidden = $vt->requests->pluck('task_id')->filter()->map(fn ($id) => (int) $id)->all();
    $rcStudent = Auth::user()->is($training->user) && ! $vt->can->requests;
    $rcMine = fn ($by) => ! $rcStudent || (int) $by === (int) Auth::id();
    $rcRows = $vt->requests->filter(fn ($r) => $rcMine($r->created_by))->map(fn ($r) => (object) [
        'label' => $r->label(), 'icon' => $r->icon(), 'until' => $r->until, 'message' => $r->message, 'state' => $r->status,
        'by' => $r->creator?->name ?? 'Control Center', 'at' => $r->created_at, 'closer' => $r->closer?->name, 'closedAt' => $r->closed_at, 'note' => $r->closed_note, 'legacy' => false,
    ])->concat(collect($relatedTasks ?? [])->reject(fn ($t) => in_array((int) $t->id, $rcHidden, true) || ! $rcMine($t->creator_user_id))->map(fn ($t) => (object) [
        'label' => $t->type()->getName(), 'icon' => $t->type()->getIcon(), 'until' => null, 'message' => $t->message ?: $t->type()->getText($t),
        'state' => match ($t->status) { \App\Helpers\TaskStatus::COMPLETED => 'done', \App\Helpers\TaskStatus::DECLINED => 'declined', default => 'open' },
        'by' => $t->creator?->name . ' to ' . $t->assignee?->name, 'at' => $t->created_at, 'closer' => $t->assignee?->name, 'closedAt' => $t->closed_at, 'note' => null, 'legacy' => true,
    ]))->sortByDesc(fn ($r) => $r->at?->getTimestamp())->values();
@endphp
<div class="card shadow mb-4" id="vtRequestsCard">
    <div class="card-header bg-primary py-3 d-flex flex-row align-items-center justify-content-between">
        <h6 class="m-0 fw-bold text-white"><i class="fas fa-list-check me-1"></i> Tasks <span class="small fw-normal">(open and closed)</span></h6>
    </div>
    @if(Auth::user()->is($training->user) && \App\Models\VatssaRequest::showsMentorAsks($training))
        <div class="card-body border-bottom small py-2"><i class="fas fa-circle-info me-1"></i>{{ \App\Models\VatssaRequest::MENTOR_ASKS }}</div>
    @endif
    <div class="card-body {{ $rcRows->isEmpty() ? '' : 'p-0' }}">
        @if($rcRows->isEmpty())
            <p class="mb-0 vt-muted">No tasks yet.</p>
        @else
            <ul class="list-group list-group-flush">
                @foreach($rcRows as $r)
                    <li class="list-group-item small">
                        <div class="d-flex align-items-center gap-2">
                            <i class="fas {{ $r->icon }} vt-muted"></i><strong>{{ $r->label }}</strong>
                            @if($r->until)<span class="vt-muted">until {{ $r->until->toEuropeanDate() }}</span>@endif
                            @if($r->legacy)<span class="vt-pill muted">old task</span>@endif
                            <span class="ms-auto vt-pill {{ ['open' => 'warn', 'done' => 'passed', 'declined' => 'not_passed'][$r->state] }}">{{ ['open' => 'Waiting', 'done' => 'Done', 'declined' => 'Declined'][$r->state] }}</span>
                        </div>
                        @if($r->message)<div class="mt-1">{{ $r->message }}</div>@endif
                        <div class="vt-muted mt-1">{{ $r->by }}, {{ $r->at?->toEuropeanDate() }}@if($r->closedAt) · {{ $r->state }}@if($r->closer) by {{ $r->closer }}@endif, {{ $r->closedAt->toEuropeanDate() }}@endif</div>
                        @if($r->note)<div class="mt-1"><em>{{ $r->note }}</em></div>@endif
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</div>
