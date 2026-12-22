@extends('layouts.app')

@section('title', 'Pipeline and theory')

@section('content')
{{-- VATSSA (22 Dec): one page. On top, where every open training stands today, per pipeline (the old Pipeline overview).
     Under it, the theory report for a period, one card per pipeline, made to be screenshotted for the mentoring team.
     Reads $pipeline (rows, total, overdue), $rows (theory report, one per pipeline and "All"), $from and $to. --}}
@include('vatssa.theory._style')
@php
    $fmt = fn ($v, $suffix = '') => $v === null ? '–' : rtrim(rtrim(number_format((float) $v, 1), '0'), '.') . $suffix;
    $all = collect($rows)->firstWhere('pipeline', 'All');
    $cards = collect($rows)->whereIn('pipeline', ['S1', 'S2', 'S3', 'C1'])->values();
    ['rows' => $pipe, 'total' => $now, 'overdue' => $overdue] = $pipeline;
    $period = $from->diffInMonths($to->copy()->addSecond(), true) >= 11.9 && $to->isToday()
        ? 'Last 12 months' : $from->toEuropeanDate() . ' to ' . $to->toEuropeanDate();
@endphp
<style>
    .vt-flow { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: .75rem; margin-bottom: 1.25rem; }
    .vt-flow .st { border: 1px solid var(--bs-border-color); border-radius: .75rem; padding: 1rem 1.1rem; background: var(--bs-body-bg); }
    .vt-flow .st.hot { border-color: #e0a526; }
    .vt-flow .lbl, .vt-card .lbl, .vt-sum .lbl { font-size: .72rem; letter-spacing: .08em; text-transform: uppercase; color: var(--bs-secondary-color); font-weight: 700; }
    .vt-flow .num { font-size: 2.6rem; font-weight: 700; line-height: 1.1; font-variant-numeric: tabular-nums; }
    .vt-flow .st.hot .num { color: #e0a526; }
    .vt-flow .sub { font-size: .85rem; color: var(--bs-secondary-color); }
    .vt-pipe td, .vt-pipe th { vertical-align: top; }
    .vt-pipe .big { font-size: 1.35rem; font-weight: 700; font-variant-numeric: tabular-nums; line-height: 1.2; }
    .vt-pipe .zero { color: var(--bs-secondary-color); opacity: .5; }
    .vt-pipe .det { font-size: .8rem; color: var(--bs-secondary-color); }
    .vt-pipe .det .bad { color: #e5484d; }
    .vt-need { border-left: 4px solid #e0a526; padding: .75rem 1rem; background: var(--bs-body-bg); border-radius: .5rem; }
    .vt-need .n { font-weight: 700; color: #e0a526; min-width: 2.2rem; display: inline-block; font-variant-numeric: tabular-nums; }
    .vt-sum { display: flex; flex-wrap: wrap; gap: 2rem; margin: .25rem 0 1.25rem; }
    .vt-sum .v { font-size: 1.9rem; font-weight: 600; line-height: 1.15; font-variant-numeric: tabular-nums; }
    .vt-sum .h { font-size: .85rem; color: var(--bs-secondary-color); }
    .vt-cards { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 1rem; }
    .vt-card { border: 1px solid var(--bs-border-color); border-radius: .5rem; padding: 1.1rem 1.2rem; background: var(--bs-body-bg); }
    .vt-card h3 { font-size: 1.3rem; font-weight: 700; margin: 0 0 .8rem; display: flex; justify-content: space-between; align-items: center; }
    .vt-card .sec { border-top: 1px solid var(--bs-border-color); padding: .7rem 0 .2rem; }
    .vt-card .r { display: flex; justify-content: space-between; gap: .5rem; margin-top: .25rem; font-variant-numeric: tabular-nums; }
    .vt-card .r b { white-space: nowrap; }
    .vt-good { color: #3fb37f; } .vt-warn { color: #e0a526; } .vt-bad { color: #e5484d; }
    @media (max-width: 1100px) { .vt-cards { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    @media (max-width: 900px) { .vt-flow { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
</style>

{{-- Today --}}
<div class="vt-flow" id="pipeline">
    <div class="st"><div class="lbl">Theory stage</div><div class="num">{{ $now['theory'] }}</div><div class="sub">Doing the theory</div></div>
    <div class="st {{ $now['waiting'] ? 'hot' : '' }}"><div class="lbl">Waiting for a mentor</div><div class="num">{{ $now['waiting'] }}</div><div class="sub">@if($now['longest'] !== null)Longest {{ $now['longest'] }} days @else No one waiting @endif</div></div>
    <div class="st {{ $now['priority'] ? 'hot' : '' }}"><div class="lbl">Priority list</div><div class="num">{{ $now['priority'] }}</div><div class="sub">Ahead of the waiting list</div></div>
    <div class="st"><div class="lbl">In training</div><div class="num">{{ $now['training'] }}</div><div class="sub">{{ $now['paused'] }} paused</div></div>
    <div class="st"><div class="lbl">Awaiting exam</div><div class="num">{{ $now['exam'] }}</div><div class="sub">Exam being booked</div></div>
</div>

<x-vatssa.card title="Per pipeline, today" icon="fa-diagram-next">
    <div class="table-responsive"><table class="table vt-table vt-pipe mb-0">
        <thead class="table-light"><tr><th>Pipeline</th><th>Theory stage</th><th>Waiting for a mentor</th><th>Priority list</th><th>In training</th><th>Paused</th><th>Awaiting exam</th></tr></thead>
        <tbody>
        @foreach($pipe as $name => $r)
            <tr>
                <td class="fw-bold text-nowrap">{{ $name }}@if($r['tasks'])<span class="vt-pill special ms-2" title="Open tasks">{{ $r['tasks'] }} {{ $r['tasks'] === 1 ? 'task' : 'tasks' }}</span>@endif</td>
                <td><span class="big {{ $r['theory'] ? '' : 'zero' }}">{{ $r['theory'] }}</span></td>
                <td><span class="big {{ $r['waiting'] ? '' : 'zero' }}" @if($r['waiting']) style="color:#e0a526" @endif>{{ $r['waiting'] }}</span>
                    @if($r['longest'] !== null)<div class="det">longest {{ $r['longest'] }} days</div>@endif</td>
                <td><span class="big {{ $r['priority'] ? '' : 'zero' }}" @if($r['priority']) style="color:#e0a526" @endif>{{ $r['priority'] }}</span></td>
                <td><span class="big {{ $r['training'] ? '' : 'zero' }}">{{ $r['training'] }}</span>
                    @if($r['checks'])<div class="det"><span class="bad">{{ $r['checks'] }} activity check{{ $r['checks'] === 1 ? '' : 's' }} open</span></div>@endif</td>
                <td><span class="big {{ $r['paused'] ? '' : 'zero' }}">{{ $r['paused'] }}</span></td>
                <td><span class="big {{ $r['exam'] ? '' : 'zero' }}">{{ $r['exam'] }}</span></td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
</x-vatssa.card>

@if($now['waiting'] || $now['priority'] || $overdue)
    <div class="vt-need mb-4">
        <h6 class="fw-bold mb-2">Where we need you</h6>
        @if($now['priority'])<div><span class="n">{{ $now['priority'] }}</span>on the priority list need a mentor first.</div>@endif
        @if($now['waiting'])<div><span class="n">{{ $now['waiting'] }}</span>waiting for a mentor, the longest for {{ $now['longest'] }} days.</div>@endif
        @if($overdue)<div><span class="n">{{ $overdue }}</span>open task{{ $overdue === 1 ? '' : 's' }} older than a week. <a href="{{ route('vatssa.requests.index') }}">Open Special requests</a></div>@endif
    </div>
@endif

{{-- The period --}}
<div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mt-4 mb-2">
    <div><h4 class="mb-0">Theory and waiting</h4><div class="vt-muted">{{ $period }} · all areas and training types</div></div>
    <form method="GET" class="d-flex flex-wrap gap-2 align-items-end">
        <div><label class="form-label small mb-0">From</label><input type="date" name="from" class="form-control form-control-sm" value="{{ $from->format('Y-m-d') }}"></div>
        <div><label class="form-label small mb-0">To</label><input type="date" name="to" class="form-control form-control-sm" value="{{ $to->format('Y-m-d') }}"></div>
        <button class="btn btn-sm btn-primary">Show</button>
        <div class="btn-group btn-group-sm ms-1">
            @foreach([3 => '3 months', 6 => '6 months', 12 => '12 months'] as $months => $label)
                <a class="btn btn-outline-secondary" href="?from={{ now()->subMonths($months)->format('Y-m-d') }}&to={{ now()->format('Y-m-d') }}">{{ $label }}</a>
            @endforeach
        </div>
    </form>
</div>

<div class="vt-sum">
    <div><div class="lbl">Days until a mentor</div><div class="v">{{ $fmt($all['historical_wait']) }}<span class="fs-6 vt-muted"> days</span></div><div class="h">average, for those who got one</div></div>
    <div><div class="lbl">Waiting over 3 months</div><div class="v {{ $all['over_3_months'] ? 'vt-warn' : '' }}">{{ $all['over_3_months'] }}</div><div class="h">{{ $all['over_2_months'] }} over 2 months</div></div>
    <div><div class="lbl">Theory pass rate</div><div class="v vt-good">{{ $fmt($all['pass_rate'], '%') }}</div><div class="h">pass on first try {{ $fmt($all['first_pass_rate'], '%') }}</div></div>
    <div><div class="lbl">CPT pass on first try</div><div class="v">{{ $fmt($all['cpt_first_pass'], '%') }}</div><div class="h">{{ $all['active'] }} in training now</div></div>
</div>

<div class="vt-cards mb-4">
    @foreach($cards as $c)
        <div class="vt-card">
            <h3>{{ $c['pipeline'] }}<span class="vt-pill muted">{{ $c['active'] }} in training</span></h3>
            <div class="sec">
                <div class="lbl">Theory</div>
                <div class="r"><span>In the stage</span><b>{{ $c['in_theory'] }}</b></div>
                <div class="r"><span>Pass rate</span><b class="vt-good">{{ $fmt($c['pass_rate'], '%') }}</b></div>
                <div class="r"><span>Pass on first try</span><b>{{ $fmt($c['first_pass_rate'], '%') }}</b></div>
                <div class="r"><span>Average days to pass</span><b>{{ $fmt($c['days_to_pass']) }}</b></div>
            </div>
            <div class="sec">
                <div class="lbl">Waiting for a mentor</div>
                <div class="r"><span>Waiting now</span><b class="{{ $c['waiting_now'] ? 'vt-warn' : '' }}">{{ $c['waiting_now'] }}</b></div>
                <div class="r"><span>Days until a mentor</span><b>{{ $fmt($c['historical_wait']) }}</b></div>
                <div class="r"><span>Longest now</span><b>{{ $fmt($c['longest_wait'], ' days') }}</b></div>
                <div class="r"><span>Over 2 months</span><b class="{{ $c['over_2_months'] ? 'vt-warn' : '' }}">{{ $c['over_2_months'] }}</b></div>
                <div class="r"><span>Over 3 months</span><b class="{{ $c['over_3_months'] ? 'vt-bad' : '' }}">{{ $c['over_3_months'] }}</b></div>
            </div>
            <div class="sec">
                <div class="lbl">Training</div>
                <div class="r"><span>Students per mentor</span><b>{{ $fmt($c['per_mentor']) }}</b></div>
                <div class="r"><span>Sessions to rating</span><b>{{ $fmt($c['sessions_to_rating']) }}</b></div>
                <div class="r"><span>CPT pass on first try</span><b class="vt-good">{{ $fmt($c['cpt_first_pass'], '%') }}</b></div>
            </div>
        </div>
    @endforeach
</div>
<p class="vt-muted small">Days until a mentor: from the queue date to the start of Active training, for trainings that started in the period. Over 2 or 3 months: waiting now, by queue date. Pass rates count Moodle attempts in the period.</p>
@endsection
