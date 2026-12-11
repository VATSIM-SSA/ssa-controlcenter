@extends('layouts.app')

@section('title', 'Theory')
@section('title-flex') {{-- as on Open requests (4 Dec) --}}
    <div>
        @can('create', \App\Models\Training::class)
            <a href="{{ route('training.create') }}" class="btn btn-outline-success"><i class="fas fa-plus"></i> Add new request</a>
        @endcan
    </div>
@endsection

@section('content')
@include('vatssa.theory._style')
@php
    $perTraining = (int) config('vatssa.moodle.attempts_per_training', 3);
    $examRatings = \App\Models\VatssaTheoryExam::where('active', true)->pluck('rating_id')->all();
    $rows = $trainings->map(function ($training) use ($metas, $results, $perTraining, $examRatings) {
        $meta = $metas->get($training->id);
        $mine = ($results->get($training->user_id) ?? collect())->whereIn('rating_id', $training->ratings->pluck('id'))->sortBy('finished_at');
        $allowed = $perTraining + (int) ($meta?->attempts_granted ?? 0);
        $failed = $mine->where('passed', false)->whereNotNull('score_percent')->count();
        $sync = $meta?->moodle_sync_state ?? 'pending';
        $hasExam = $training->ratings->pluck('id')->intersect($examRatings)->isNotEmpty();
        $state = match (true) {
            ! $hasExam => 'no_exam',
            $sync === 'no_account' => 'no_account',
            $sync === 'failed' => 'failing',
            $mine->isNotEmpty() && $failed >= $allowed => 'out',
            $mine->isNotEmpty() => 'attempting',
            $sync === 'ok' => 'enrolled',
            default => 'pending',
        };

        return (object) [
            'training' => $training, 'meta' => $meta, 'attempts' => $mine, 'allowed' => $allowed, 'state' => $state,
            'group' => \App\Services\VatssaPipelines::of($training), 'best' => $mine->max('score_percent'), 'days' => (int) $training->created_at->diffInDays(now(), true),
        ];
    });
    $count = fn ($state) => $rows->where('state', $state)->count();
    $labels = [
        'no_account' => ['No Moodle account', 'warn', 'fa-user-clock'],
        'pending' => ['Not synced', 'muted', 'fa-clock'],
        'enrolled' => ['Enrolled', 'overridden', 'fa-book-open'],
        'attempting' => ['Attempted, not passed', 'overridden', 'fa-pen'],
        'out' => ['Out of attempts', 'danger', 'fa-circle-xmark'],
        'failing' => ['Sync failing', 'danger', 'fa-triangle-exclamation'],
        'no_exam' => ['No exam linked', 'muted', 'fa-link-slash'],
    ];
@endphp

@include('vatssa.partials.pipeline-tabs', ['counts' => $rows->countBy('group')->all()])

<div class="card shadow mb-4">
    <div class="card-header bg-primary py-3 d-flex flex-wrap gap-2 align-items-center justify-content-between">
        <h6 class="m-0 fw-bold text-white"><i class="fas fa-graduation-cap me-1"></i> Students in the Theory stage</h6>
        <span class="text-white-50 small">{{ $rows->count() }} students · on average {{ $rows->isEmpty() ? '–' : (int) round($rows->avg('days')) }} days since applying</span>
    </div>
    <div class="card-body p-0">
        @if($rows->isEmpty())
            <div class="text-center py-5 vt-muted"><i class="fas fa-mug-hot fa-2x mb-2"></i><p class="mb-0">Nobody is on theory right now.</p></div>
        @else
            <div class="table-responsive">
                <table class="table table-hover vt-table mb-0" id="vtTable">
                    <thead class="table-light">
                        <tr><th>Student</th><th>Training</th><th>Moodle</th><th>Attempts</th><th style="min-width: 9rem">Best score</th><th>Applied</th><th></th></tr>
                        {{-- The filters sit under their column, as in the standard CC tables (4 Dec). --}}
                        <tr class="vt-filterrow">
                            <th><input type="search" class="form-control form-control-sm" placeholder="Name or CID" id="vtSearch" aria-label="Search name or CID"></th>
                            <th><select class="form-select form-select-sm" id="vtArea" aria-label="Area">
                                <option value="">Every area</option>
                                @foreach($rows->map(fn ($r) => $r->training->area?->name)->filter()->unique()->sort() as $area)<option value="{{ strtolower($area) }}">{{ $area }}</option>@endforeach
                            </select></th>
                            <th><select class="form-select form-select-sm" id="vtState" aria-label="Moodle">
                                <option value="">Any ({{ $rows->count() }})</option>
                                @foreach($labels as $key => [$label])@if($count($key))<option value="{{ $key }}">{{ $label }} ({{ $count($key) }})</option>@endif @endforeach
                            </select></th>
                            <th><select class="form-select form-select-sm" id="vtAttempts" aria-label="Attempts">
                                <option value="">Any</option>
                                <option value="0">None</option>
                                <option value="1">1</option>
                                <option value="2">2</option>
                                <option value="3">3 or more</option>
                            </select></th>
                            <th></th>
                            <th><select class="form-select form-select-sm" id="vtAge" aria-label="Time on theory">
                                <option value="">Any time</option>
                                <option value="30">Over 30 days</option>
                                <option value="90">Over 90 days</option>
                                <option value="180">Over 180 days</option>
                            </select></th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                    @foreach($rows->sortBy(fn ($r) => array_search($r->state, ['out', 'failing', 'no_exam', 'no_account', 'pending', 'attempting', 'enrolled'], true) * 100000 - $r->days) as $row)
                        @php([$label, $tone, $icon] = $labels[$row->state])
                        <tr data-state="{{ $row->state }}" data-group="{{ $row->group }}" data-ratings="|{{ strtolower($row->training->ratings->pluck('name')->implode('|')) }}|" data-attempts="{{ $row->attempts->whereNotNull('score_percent')->count() }}" data-area="{{ strtolower($row->training->area?->name) }}" data-days="{{ $row->days }}" data-search="{{ strtolower($row->training->user->name . ' ' . $row->training->user_id) }}">
                            <td><a href="{{ route('training.show', $row->training->id) }}" class="fw-semibold">{{ $row->training->user->name }}</a><div class="small">@can('view', $row->training->user)<a href="{{ route('user.show', $row->training->user_id) }}" class="vt-muted" title="Member page">{{ $row->training->user_id }}</a>@else<span class="vt-muted">{{ $row->training->user_id }}</span>@endcan</div></td>
                            <td>{{ $row->training->getInlineRatings() }} <span class="vt-muted">{{ $row->training->area?->name }}</span>
                                <div class="small vt-muted">{{ \App\Http\Controllers\TrainingController::$types[$row->training->type]['text'] ?? '' }} · {{ $row->training->status->label() }}</div></td>
                            <td><span class="vt-pill {{ $tone }}" @if($row->state === 'failing') title="{{ $row->meta?->moodle_sync_error }}" @endif><i class="fas {{ $icon }}"></i>{{ $label }}</span></td>
                            <td>
                                @if($row->state === 'no_exam')
                                    <span class="small vt-muted">Needs Pass by override</span>
                                @else
                                <span class="vt-dots">
                                    @foreach($row->attempts->take(10) as $a)<span class="vt-dot {{ $a->passed ? 'pass' : ($a->score_percent === null ? 'pending' : 'fail') }}" title="Attempt {{ $a->attempt_number }}: {{ $a->score_percent !== null ? rtrim(rtrim(number_format($a->score_percent, 2), '0'), '.') . '%' : 'being marked' }}"></span>@endforeach
                                    @for($i = $row->attempts->count(); $i < min($row->allowed, 10); $i++)<span class="vt-dot"></span>@endfor
                                </span>
                                <div class="small vt-muted">{{ $row->attempts->count() }} of {{ $row->allowed }}@if($row->meta?->attempts_granted) ({{ $row->meta->attempts_granted }} extra)@endif</div>
                                @endif
                            </td>
                            <td>
                                @if($row->best !== null)
                                    <div class="d-flex align-items-center gap-2"><div class="vt-bar flex-grow-1"><span style="width: {{ max(2, min(100, $row->best)) }}%"></span></div><span class="small">{{ rtrim(rtrim(number_format($row->best, 2), '0'), '.') }}%</span></div>
                                @else
                                    <span class="vt-muted small">–</span>
                                @endif
                            </td>
                            <td class="text-nowrap">{{ $row->training->created_at->toEuropeanDate() }}<div class="small {{ $row->days > 60 ? 'text-danger' : 'vt-muted' }}">{{ $row->days }} days</div></td>
                            <td class="text-end"><a href="{{ route('training.show', $row->training->id) }}" class="btn btn-sm btn-outline-primary">Open</a></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            <p class="small vt-muted px-3 py-2 mb-0" id="vtEmpty" style="display: none">No student matches.</p>
        @endif
    </div>
</div>
@endsection

@section('js')
<script>
(function () {
    var group = '', search = document.getElementById('vtSearch');
    function apply() {
        var q = ((search && search.value) || '').toLowerCase().trim(), shown = 0;
        document.querySelectorAll('#vtTable tbody tr').forEach(function (row) {
            var st = document.getElementById('vtState').value, at = document.getElementById('vtAttempts').value,
                ar = document.getElementById('vtArea').value, ag = document.getElementById('vtAge').value, n = +row.dataset.attempts;
            var ok = (!st || row.dataset.state === st) && (!group || row.dataset.group === group)
                && (at === '' || (at === '3' ? n >= 3 : n === +at))
                && (!ar || row.dataset.area === ar)
                && (!ag || +row.dataset.days > +ag) && (!q || row.dataset.search.indexOf(q) !== -1);
            row.style.display = ok ? '' : 'none';
            if (ok) { shown++; }
        });
        var empty = document.getElementById('vtEmpty');
        if (empty) { empty.style.display = shown ? 'none' : ''; }
    }
    group = window.vtPipelineTabs(function (g) { group = g; apply(); });
    if (search) { search.addEventListener('input', apply); }
    ['vtState', 'vtAttempts', 'vtArea', 'vtAge'].forEach(function (id) { document.getElementById(id).addEventListener('change', apply); });
    apply();
})();
</script>
@endsection
