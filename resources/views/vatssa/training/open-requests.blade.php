{{-- VATSSA theory stage: Open requests, tabbed by pipeline (one Pipeline Coordinator each). Top to bottom: Awaiting
     exam, In training, Needs a new mentor, Waiting for a mentor. Requests and tasks are not a list of their own: each
     shows as an "action needed" chip on its training's row, and "Action needed only" filters to those rows. Replaces upstream's single table while
     VATSSA_THEORY_STAGE is on. Paused trainings have their own section; empty sections are not shown. $openTrainings arrives from VatssaTheoryListController::orderOpen (theory stage left
     out, needs-mentor and waiting list in order, metas attached). Every section is an x-vatssa.card with the same
     columns where it can: Pipeline, Student, Training, then what that section is about, then Open. --}}
@include('vatssa.theory._style')
@php
    use App\Helpers\TrainingStatus;
    use App\Services\VatssaPipelines;

    $all = collect($openTrainings)->values()->each(fn ($t) => $t->vatssa_group = VatssaPipelines::of($t));
    $metas = \App\Models\VatssaTrainingMeta::peekMany($all);
    $lastReports = \Illuminate\Support\Facades\DB::table('training_reports')->whereIn('training_id', $all->pluck('id'))->where('draft', false)
        ->groupBy('training_id')->selectRaw('training_id, MAX(report_date) as last')->pluck('last', 'training_id');
    $requests = \App\Models\VatssaRequest::open()->with(['training.ratings', 'training.area', 'student', 'creator'])->orderBy('created_at')->get()
        ->filter(fn ($r) => $r->training !== null && Auth::user()->can('vatssaRequests', $r->training)); // only the viewer's own areas
    $openBy = $requests->groupBy('training_id');
    // Activity checks (interest emails) waiting for the student's answer, with their deadline.
    $checks = \App\Models\TrainingInterest::whereIn('training_id', $all->pluck('id'))->whereNull('confirmed_at')
        ->where('expired', \App\Helpers\InterestStatus::NOT_EXPIRED)->pluck('deadline', 'training_id');
    // Special requests (3 Dec): green, and all on their own page; counted per tab on the toolbar button.
    $special = $requests->filter(fn ($r) => $r->isSpecial());

    // Paused trainings have their own section and leave the working lists until they resume.
    $paused = $all->filter(fn ($t) => $metas[$t->id]->isPaused($t));
    $working = $all->diffKeys($paused);
    $needsMentor = $working->filter(fn ($t) => ! empty($t->vatssa_needs_mentor));
    $waiting = $working->filter(fn ($t) => VatssaPipelines::isWaiting($t) && empty($t->vatssa_needs_mentor));
    $active = $working->filter(fn ($t) => $t->status === TrainingStatus::ACTIVE_TRAINING && empty($t->vatssa_needs_mentor));
    $exam = $working->filter(fn ($t) => $t->status === TrainingStatus::AWAITING_EXAM);
    $byPipeline = fn ($set) => $set->sortBy(fn ($t) => array_search($t->vatssa_group, VatssaPipelines::ALL, true))->values();

    // The Type column (3 Dec): the Pipeline column already names the rating, so the type leads. Standard is plain; any
    // other type (Refresh, Transfer, Fast-track, Familiarisation) is a pill so it stands out. The rating shows only
    // when it adds something: an endorsement, or more than one rating.
    $ratingOf = function ($t) use ($types) {
        $type = $types[$t->type]['text'] ?? '';
        $names = $t->ratings->pluck('name')->implode(' + ');
        $html = (int) $t->type === 1 ? e($type) : '<span class="vt-pill overridden">' . e($type) . '</span>';

        return $html . ($names !== $t->vatssa_group ? ' <span class="small vt-muted">' . e($names) . '</span>' : '');
    };
    $rowAttrs = fn ($t, $extra = '') => 'class="' . ($openBy->has($t->id) ? 'vt-hastask' . ($openBy->get($t->id)->contains(fn ($r) => $r->isSpecial()) ? ' special' : '') : '') . '" data-action="' . ($openBy->has($t->id) ? '1' : '') . '" data-group="' . e($t->vatssa_group) . '" data-search="' . e(strtolower($t->user->name . ' ' . $t->user_id . ' ' . $extra)) . '" data-area="' . e(strtolower($t->area?->name)) . '"';
    $lastReport = fn ($t) => $lastReports->get($t->id) ? \Illuminate\Support\Carbon::parse($lastReports->get($t->id)) : null;
    $open = fn ($t, $label = 'Open') => '<a href="' . route('training.show', $t->id) . '" class="btn btn-sm btn-outline-primary">' . $label . '</a>';
    $areas = $all->pluck('area.name')->filter()->unique()->sort()->values();
    $legacyTasks = \App\Models\Task::where('status', \App\Helpers\TaskStatus::PENDING->value)->with('assignee', 'subject', 'subjectTraining.area')->get()
        ->filter(fn ($t) => $t->subjectTraining && Auth::user()->can('vatssaRequests', $t->subjectTraining));
@endphp

@include('vatssa.partials.pipeline-tabs', ['counts' => $all->countBy('vatssa_group')->all(), 'needs' => $needsMentor->countBy('vatssa_group')->all(),
    'actions' => $requests->countBy(fn ($r) => VatssaPipelines::of($r->training))->all()])

{{-- Redesign (3 Dec): one toolbar (filters left, the related pages right). Sections fold, closed by default; their
     header shows the count, what needs doing (purple) and special requests (green). Special requests have their own
     page, including those on trainings these lists do not show. --}}
<div class="vt-toolbar mb-3">
    <div class="filters">
        <input type="search" class="form-control form-control-sm" placeholder="Search name or CID" id="vtOpenSearch">
        <select class="form-select form-select-sm" id="vtOpenArea">
            <option value="">All areas</option>
            @foreach($areas as $area)<option value="{{ strtolower($area) }}">{{ $area }}</option>@endforeach
        </select>
        <div class="form-check form-switch m-0">
            <input class="form-check-input" type="checkbox" id="vtOpenAction">
            <label class="form-check-label small" for="vtOpenAction">Action needed only <span class="vt-muted" id="vtOpenActionCount"></span></label>
        </div>
    </div>
    <div class="links">
        @can('vatssaSpecialRequests')<a href="{{ route('vatssa.requests.index') }}" class="btn btn-sm btn-outline-success"><i class="fas fa-star"></i> Special requests <span class="badge vt-special-badge ms-1" id="vtSpecialCount">{{ $special->count() }}</span></a>
            @foreach($special as $sr)<span class="vt-sp d-none" data-group="{{ VatssaPipelines::of($sr->training) }}"></span>@endforeach @endcan
        @can('vatssaTheoryList')<a href="{{ route('vatssa.theory.list') }}" class="btn btn-sm btn-outline-primary"><i class="fas fa-graduation-cap"></i> Theory stage</a>@endcan
        @if(Auth::user()->hasPermission('training.statistics.view'))<a href="{{ route('vatssa.stats.pipeline') }}" class="btn btn-sm btn-outline-primary"><i class="fas fa-diagram-next"></i> Pipeline overview</a>@endif
    </div>
</div>




@if($exam->isNotEmpty())
<x-vatssa.card class="vt-open-section" :collapsible="true" title="Awaiting exam" icon="fa-flag-checkered" :count="$exam->count()">
        <div class="table-responsive"><table class="table table-hover vt-table mb-0">
            <thead class="table-light"><tr><th>Pipeline</th><th>Student</th><th>Type</th><th>Mentor</th><th>Last report</th><th>Area</th><th></th></tr></thead>
            <tbody>
            @foreach($byPipeline($exam) as $t)
                <tr {!! $rowAttrs($t) !!}>
                    <td class="vt-muted">{{ $t->vatssa_group }}</td>
                    @include('vatssa.partials.student-cell', ['rows' => $openBy->get($t->id, collect())])
                    <td>{!! $ratingOf($t) !!}</td>
                    <td>{{ $t->getInlineMentors() ?: '–' }}</td>
                    @php $last = $lastReport($t); $quiet = $last ? (int) $last->diffInDays(now(), true) : null; @endphp
                    <td>@if($last){{ $last->toEuropeanDate() }}<div class="small {{ $quiet > 21 ? 'text-danger' : 'vt-muted' }}">{{ $quiet }} days ago</div>@else<span class="vt-muted">None yet</span>@endif</td>
                    <td>{{ $t->area?->name }}</td>
                    <td class="text-end">{!! $open($t) !!}</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
</x-vatssa.card>
@endif

@if($active->isNotEmpty())
<x-vatssa.card class="vt-open-section" :collapsible="true" title="In training" icon="fa-chalkboard-user" :count="$active->count()">
        <div class="table-responsive"><table class="table table-hover vt-table mb-0">
            <thead class="table-light"><tr><th>Pipeline</th><th>Student</th><th>Type</th><th>Mentor</th><th>Last report</th><th>Area</th><th></th></tr></thead>
            <tbody>
            @foreach($byPipeline($active) as $t)
                @php $last = $lastReport($t); $quiet = $last ? (int) $last->diffInDays(now(), true) : null; @endphp
                <tr {!! $rowAttrs($t, $t->getInlineMentors()) !!}>
                    <td class="vt-muted">{{ $t->vatssa_group }}</td>
                    @include('vatssa.partials.student-cell', ['rows' => $openBy->get($t->id, collect())])
                    <td>{!! $ratingOf($t) !!}</td>
                    <td>{{ $t->getInlineMentors() ?: '–' }}</td>
                    <td>@if($last){{ $last->toEuropeanDate() }}<div class="small {{ $quiet > 21 ? 'text-danger' : 'vt-muted' }}">{{ $quiet }} days ago</div>@else<span class="vt-muted">None yet</span>@endif
                        @if($checks->has($t->id))<div><span class="vt-pill warn" title="Interest email sent; the training closes if not answered"><i class="fas fa-envelope-circle-check"></i>Activity check: answer by {{ \Illuminate\Support\Carbon::parse($checks[$t->id])->toEuropeanDate() }}</span></div>@endif</td>
                    <td>{{ $t->area?->name }}</td>
                    <td class="text-end">{!! $open($t) !!}</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
</x-vatssa.card>
@endif

@if($needsMentor->isNotEmpty())
<x-vatssa.card class="vt-open-section" :collapsible="true" title="Priority: needs a mentor" icon="fa-bolt" :count="$needsMentor->count()" :alert="true" note="Lost a mentor, or moved here; ahead of the waiting list, oldest first">
        <div class="table-responsive"><table class="table table-hover vt-table mb-0">
            <thead class="table-light"><tr><th>Pipeline</th><th>Student</th><th>Type</th><th>On priority since</th><th></th><th>Area</th><th></th></tr></thead>
            <tbody>
            @foreach($needsMentor as $t)
                @php $lost = $metas[$t->id]->mentor_lost_at; @endphp
                <tr {!! $rowAttrs($t) !!}>
                    <td class="vt-muted">{{ $t->vatssa_group }}</td>
                    @include('vatssa.partials.student-cell', ['rows' => $openBy->get($t->id, collect())])
                    <td>{!! $ratingOf($t) !!} <span class="small vt-muted">· {{ $t->status->label() }}</span></td>
                    <td>{{ $lost?->toEuropeanDate() }}<div class="small text-danger">{{ (int) $lost?->diffInDays(now(), true) }} days{{ $metas[$t->id]->priority_reason ? ' · ' . $metas[$t->id]->priority_reason : '' }}</div></td>
                    <td></td>
                    <td>{{ $t->area?->name }}</td>
                    <td class="text-end text-nowrap"><a href="{{ route('training.show', $t->id) }}?vt=vtAssign" class="btn btn-sm btn-primary me-1">Assign mentor</a>{!! $open($t) !!}</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
</x-vatssa.card>
@endif

@if($waiting->isNotEmpty())
<x-vatssa.card class="vt-open-section" :collapsible="true" title="Waiting for a mentor" icon="fa-hourglass-half" :count="$waiting->count()" note="Queue-date order: theory passed, or applied if later">
        <div class="table-responsive"><table class="table table-hover vt-table mb-0">
            <thead class="table-light"><tr><th>Pipeline</th><th>Student</th><th>Type</th><th>Waiting since</th><th></th><th>Area</th><th></th></tr></thead>
            <tbody>
            @foreach($waiting->groupBy('vatssa_group')->sortBy(fn ($set, $g) => array_search($g, VatssaPipelines::ALL, true)) as $group => $set)
                {{-- The place counts every area of the pipeline, as on the training page (2 Dec), even for a coordinator who sees only some. --}}
                @php $places = VatssaPipelines::waitingList($group)->pluck('id')->flip(); @endphp
                @foreach($set->sortBy(fn ($t) => $places[$t->id] ?? PHP_INT_MAX)->values() as $t)
                    @php $meta = $metas[$t->id]; $since = VatssaPipelines::since($t, $meta); $days = (int) $since->diffInDays(now(), true); @endphp
                    <tr {!! $rowAttrs($t) !!}>
                        <td class="vt-muted text-nowrap"><span class="vt-pill muted me-1" title="Place in the list">#{{ isset($places[$t->id]) ? $places[$t->id] + 1 : '–' }}</span>{{ $t->vatssa_group }}</td>
                        @include('vatssa.partials.student-cell', ['rows' => $openBy->get($t->id, collect())])
                        <td>{!! $ratingOf($t) !!}
                            <div class="mt-1"><span class="vt-pill {{ $meta->theory_state }}">{{ \App\Models\VatssaTrainingMeta::label($meta->theory_state) }}</span></div></td>
                        <td>{{ $since->toEuropeanDate() }}<div class="small {{ $days > 90 ? 'text-danger' : ($days > 45 ? 'text-warning' : 'vt-muted') }}">{{ $days }} days</div></td>
                        <td></td>
                        <td>{{ $t->area?->name }}</td>
                        <td class="text-end text-nowrap">@can('vatssaQueueDate', $t)<a href="{{ route('training.show', $t->id) }}?vt=vtMove" class="btn btn-sm btn-outline-secondary me-1" title="Change this student's place in the list"><i class="fas fa-up-down"></i> Move</a>@endcan{!! $open($t) !!}</td>
                    </tr>
                @endforeach
            @endforeach
            </tbody>
        </table></div>
</x-vatssa.card>
@endif

@if($paused->isNotEmpty())
<x-vatssa.card class="vt-open-section" :collapsible="true" title="Paused" icon="fa-pause" :count="$paused->count()" note="Back in their list when the pause ends">
        <div class="table-responsive"><table class="table table-hover vt-table mb-0">
            <thead class="table-light"><tr><th>Pipeline</th><th>Student</th><th>Type</th><th>Until</th><th>Mentor</th><th>Reason</th><th></th></tr></thead>
            <tbody>
            @foreach($byPipeline($paused) as $t)
                @php $meta = $metas[$t->id]; @endphp
                <tr {!! $rowAttrs($t) !!}>
                    <td class="vt-muted">{{ $t->vatssa_group }}</td>
                    @include('vatssa.partials.student-cell', ['rows' => $openBy->get($t->id, collect())])
                    <td>{!! $ratingOf($t) !!} <span class="small vt-muted">· {{ $t->status->label() }}</span></td>
                    <td>{{ $meta->paused_until?->toEuropeanDate() ?? 'No end date' }}</td>
                    <td>@if($t->mentors->isNotEmpty()){{ $t->getInlineMentors() }} <span class="small vt-muted">(kept)</span>@else<span class="text-danger small"><i class="fas fa-bolt"></i> Released: priority on return</span>@endif</td>
                    <td class="small">{{ $meta->pause_reason }}</td>
                    <td class="text-end">{!! $open($t) !!}</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
</x-vatssa.card>
@endif

<div class="card shadow mb-4" id="vtOpenNothing" style="display: none"><div class="card-body text-center py-5 vt-muted">
    <i class="fas fa-user-graduate fa-2x mb-2"></i><div id="vtOpenNothingText">No students in this tab.</div></div></div>

@if($legacyTasks->isNotEmpty())
    <p class="small vt-muted mb-4">{{ $legacyTasks->count() }} old {{ $legacyTasks->count() === 1 ? 'task is' : 'tasks are' }} still open:
        {{ $legacyTasks->groupBy('assignee_user_id')->map(fn ($set) => $set->first()->assignee?->name . ' (' . $set->count() . ')')->implode(', ') }}. They close them under Tasks in the sidebar.</p>
@endif

@include('vatssa.requests._modals', ['requests' => $requests])

<script>
(function () {
    var search = document.getElementById('vtOpenSearch'), area = document.getElementById('vtOpenArea'), action = document.getElementById('vtOpenAction'), group = '';
    function apply() {
        var q = (search.value || '').toLowerCase().trim(), a = area.value;
        document.querySelectorAll('.vt-open-section tbody tr').forEach(function (row) {
            var ok = (!group || row.dataset.group === group) && (!q || (row.dataset.search || '').indexOf(q) !== -1) && (!a || row.dataset.area === a)
                && (!action.checked || row.dataset.action === '1');
            row.style.display = ok ? '' : 'none';
        });
        var inTab = function (el) { return !group || el.dataset.group === group; };
        var sp = document.getElementById('vtSpecialCount');
        if (sp) { sp.textContent = Array.prototype.filter.call(document.querySelectorAll('.vt-sp'), inTab).length; }
        var todo = Array.prototype.filter.call(document.querySelectorAll('.vt-open-section tbody tr[data-action="1"]'), inTab).length;
        document.getElementById('vtOpenActionCount').textContent = todo ? '(' + todo + ')' : '';
        // A section with nothing to show folds away; its count shows what the filter leaves. While a filter is
        // on, sections with a match open by themselves; clearing it brings back what was open before.
        var any = false, filtering = !!(q || a || action.checked);
        document.querySelectorAll('.vt-open-section').forEach(function (section) {
            var rows = Array.prototype.filter.call(section.querySelectorAll('tbody tr'), function (r) { return r.style.display !== 'none'; });
            var shown = rows.length, tasks = rows.filter(function (r) { return r.dataset.action === '1' && !r.classList.contains('special'); }).length,
                specials = rows.filter(function (r) { return r.classList.contains('special'); }).length;
            section.style.display = shown ? '' : 'none';
            section.classList.toggle('forced', filtering && shown > 0);
            var badge = section.querySelector('.card-header .vt-count');
            if (badge) { badge.textContent = shown; }
            var t = section.querySelector('.card-header .vt-todo'), s2 = section.querySelector('.card-header .vt-special-badge');
            if (t) { t.textContent = tasks + ' to do'; t.classList.toggle('d-none', !tasks); }
            if (s2) { s2.textContent = specials + ' special'; s2.classList.toggle('d-none', !specials); }
            any = any || shown > 0;
        });
        document.getElementById('vtOpenNothing').style.display = any ? 'none' : '';
        document.getElementById('vtOpenNothingText').textContent = (q || a || action.checked) ? 'No students match these filters.' : 'No students in this tab.';
    }
    document.querySelectorAll('.vt-collapsible > .card-header').forEach(function (head) {
        function toggle() {
            var section = head.parentElement, open = !section.classList.contains('open');
            section.classList.toggle('open', open);
            head.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
        head.addEventListener('click', function (e) { if (!e.target.closest('a, button, input, select')) { toggle(); } });
        head.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggle(); } });
    });
    group = window.vtPipelineTabs(function (g) { group = g; apply(); });
    search.addEventListener('input', apply);
    area.addEventListener('change', apply);
    action.addEventListener('change', apply);
    apply();
})();
</script>
