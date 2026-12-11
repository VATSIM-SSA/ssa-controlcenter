@extends('layouts.app')

@section('title', 'Special requests')

@section('content')
{{-- VATSSA (3 Dec): the special requests, the ones for the ATC Training Manager or an admin: rating upgrades, visiting
     endorsements and tasks (theory, extra attempts, anything else), plus any request on a training Open requests does
     not list. Green, as their chips on Open requests. Solo, leave, close and ready-for-exam requests are handled on the
     student's row in Open requests. Reads $requests, $legacy (old upstream tasks), $counts (pipeline => open). --}}
@include('vatssa.theory._style')
@include('vatssa.partials.pipeline-tabs', ['counts' => $counts])

<p class="vt-muted small mb-2">Rating upgrades, visiting endorsements, theory and other tasks: the requests for the ATC Training Manager or an admin. Solo, leave, close and ready-for-exam requests are on the student's row in Open requests.</p>

@if($requests->isEmpty())
    <x-vatssa.card title="Special requests" icon="fa-star" :count="0" bodyClass="p-4">
        <p class="vt-muted mb-0">Nothing to do. Rating upgrades, visiting endorsements and tasks appear here when they are raised.</p>
    </x-vatssa.card>
@else
<x-vatssa.card title="Special requests" icon="fa-star" :count="$requests->count()" note="Oldest first. Red: waiting more than a week." id="vtSpecialCard">
    <div class="table-responsive"><table class="table table-hover vt-table mb-0">
        <thead class="table-light">
            <tr><th>Task</th><th>Pipeline</th><th>Student</th><th>Type</th><th>What it says</th><th>From</th><th class="text-end">Waiting</th><th></th></tr>
            {{-- The filters sit under their column, as in the standard CC tables (4 Dec). --}}
            <tr class="vt-filterrow">
                <th><select class="form-select form-select-sm" id="vtTaskType">
        <option value="">Every type</option>
        @foreach($requests->groupBy('type') as $type => $set)
            <option value="{{ $type }}">{{ \App\Models\VatssaRequest::labelFor($type, null) }} ({{ $set->count() }})</option>
        @endforeach
    </select></th>
                <th></th>
                <th colspan="2"><input type="search" class="form-control form-control-sm" placeholder="Name, CID or text" id="vtTaskSearch" aria-label="Search name, CID or text"></th>
                <th colspan="4"></th>
            </tr>
        </thead>
        <tbody>
        @foreach($requests as $r)
            @php $age = (int) $r->created_at->diffInDays(now(), true); $t = $r->training; @endphp
            <tr data-group="{{ \App\Services\VatssaPipelines::of($t) }}" data-type="{{ $r->type }}" data-search="{{ strtolower($r->student?->name . ' ' . $r->user_id . ' ' . $r->message) }}">
                <td class="text-nowrap"><span class="vt-action special {{ $age > 7 ? 'late' : '' }}"><i class="fas {{ $r->icon() }}"></i>{{ $r->label() }}</span></td>
                <td class="vt-muted">{{ \App\Services\VatssaPipelines::of($t) }}</td>
                <td><a href="{{ route('training.show', $r->training_id) }}" class="fw-semibold">{{ $r->student?->name }}</a><div class="small">@if($r->student && Auth::user()->can('view', $r->student))<a href="{{ route('user.show', $r->user_id) }}" class="vt-muted" title="Member page">{{ $r->user_id }}</a>@else<span class="vt-muted">{{ $r->user_id }}</span>@endif</div></td>
                <td class="small">@if((int) $t->type === 1){{ \App\Http\Controllers\TrainingController::$types[1]['text'] }}@else<span class="vt-pill overridden">{{ \App\Http\Controllers\TrainingController::$types[$t->type]['text'] ?? '' }}</span>@endif@if($t->getInlineRatings() !== \App\Services\VatssaPipelines::of($t)) <span class="vt-muted">{{ $t->getInlineRatings() }}</span>@endif<div class="vt-muted">{{ $t->status->label() }}</div></td>
                <td class="small" style="max-width: 28rem">{{ \Illuminate\Support\Str::limit($r->message, 160) }}@if($r->until)<div class="vt-muted">Until {{ $r->until->toEuropeanDate() }}</div>@endif</td>
                <td class="small text-nowrap">{{ $r->creator?->name ?? 'Control Center' }}</td>
                <td class="text-end small text-nowrap {{ $age > 7 ? 'text-danger' : '' }}">{{ $age }}d</td>
                <td class="text-end"><button type="button" class="btn btn-sm btn-success" data-bs-toggle="modal" data-bs-target="#vtRqDone{{ $r->id }}">Handle</button></td>
            </tr>
        @endforeach
            <tr id="vtSpecialNone" style="display: none"><td colspan="8" class="text-center vt-muted py-4">No special requests in this tab.</td></tr>
        </tbody>
    </table></div>
</x-vatssa.card>
@endif

@if($legacy->isNotEmpty())
    <x-vatssa.card title="Old tasks (from before the theory stage)" icon="fa-clock-rotate-left" :count="$legacy->count()" bodyClass="p-3">
        <p class="small vt-muted mb-2">Upstream's tasks are no longer created. Close these on the old Tasks page.</p>
        <ul class="mb-0 small">@foreach($legacy as $task)<li>{{ $task->type()->getName() }}: {{ $task->subjectTraining?->user?->name }} · to {{ $task->assignee?->name }} · <a href="{{ route('tasks') }}">open</a></li>@endforeach</ul>
    </x-vatssa.card>
@endif

@include('vatssa.requests._modals', ['requests' => $requests])
@endsection

@section('js')
<script>
(function () {
    var rows = document.querySelectorAll('tr[data-type]'), card = document.getElementById('vtSpecialCard');
    var search = document.getElementById('vtTaskSearch'), type = document.getElementById('vtTaskType'), group = '';
    function apply() {
        var q = (search.value || '').toLowerCase();
        rows.forEach(function (r) {
            r.hidden = (group && r.dataset.group !== group) || (type.value && r.dataset.type !== type.value) || (q && r.dataset.search.indexOf(q) === -1);
        });
        // The count in the header is what the tab and filters leave, not the total.
        var shown = Array.prototype.filter.call(rows, function (r) { return !r.hidden; }).length;
        card.querySelector('.card-header .badge').textContent = shown;
        document.getElementById('vtSpecialNone').style.display = shown ? 'none' : '';
        document.getElementById('vtSpecialNone').firstElementChild.textContent = (q || type.value) ? 'No special requests match these filters.' : 'No special requests in this tab.';
    }
    group = window.vtPipelineTabs(function (g) { group = g; apply(); });
    search.addEventListener('input', apply);
    type.addEventListener('change', apply);
    apply();
})();
</script>
@endsection
