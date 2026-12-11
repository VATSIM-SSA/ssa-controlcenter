@extends('layouts.app')

@section('title', 'Pipeline overview')

@section('content')
{{-- VATSSA (3 Dec): where every open training stands today, per pipeline, all areas. Reads $rows (pipeline => counts),
     $total and $overdue. Counts: Theory stage; waiting list; priority list; in training (with a mentor, on leave);
     awaiting exam; open tasks. --}}
@include('vatssa.theory._style')
<style>
    .vt-flow { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: .75rem; margin-bottom: 1.25rem; }
    .vt-flow .st { border: 1px solid var(--bs-border-color); border-radius: .75rem; padding: 1rem 1.1rem; background: var(--bs-body-bg); position: relative; }
    .vt-flow .st.hot { border-color: #e0a526; }
    .vt-flow .lbl { font-size: .72rem; letter-spacing: .08em; text-transform: uppercase; color: var(--bs-secondary-color); }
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
    @media (max-width: 900px) { .vt-flow { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
</style>

<p class="vt-muted mb-3">Every open training today, all areas and training types. The Theory stage and the waiting list come first; a student moves right as they go.</p>

<div class="vt-flow">
    <div class="st"><div class="lbl">Theory stage</div><div class="num">{{ $total['theory'] }}</div><div class="sub">Doing the theory</div></div>
    <div class="st {{ $total['waiting'] ? 'hot' : '' }}"><div class="lbl">Waiting for a mentor</div><div class="num">{{ $total['waiting'] }}</div><div class="sub">@if($total['longest'] !== null)Longest {{ $total['longest'] }} days @else No one waiting @endif</div></div>
    <div class="st {{ $total['priority'] ? 'hot' : '' }}"><div class="lbl">Priority list</div><div class="num">{{ $total['priority'] }}</div><div class="sub">Ahead of the waiting list</div></div>
    <div class="st"><div class="lbl">In training</div><div class="num">{{ $total['training'] }}</div><div class="sub">{{ $total['mentoring'] }} with a mentor · {{ $total['leave'] }} on leave</div></div>
    <div class="st"><div class="lbl">Awaiting exam</div><div class="num">{{ $total['exam'] }}</div><div class="sub">Exam being booked</div></div>
</div>

<x-vatssa.card title="Per pipeline" icon="fa-diagram-next">
    <div class="table-responsive"><table class="table vt-table vt-pipe mb-0">
        <thead class="table-light"><tr><th>Pipeline</th><th>Theory stage</th><th>Waiting for a mentor</th><th>Priority list</th><th>In training</th><th>Awaiting exam</th><th>Open tasks</th></tr></thead>
        <tbody>
        @foreach($rows as $pipeline => $r)
            <tr>
                <td class="fw-bold">{{ $pipeline }}</td>
                <td><span class="big {{ $r['theory'] ? '' : 'zero' }}">{{ $r['theory'] }}</span></td>
                <td><span class="big {{ $r['waiting'] ? '' : 'zero' }}" @if($r['waiting']) style="color:#e0a526" @endif>{{ $r['waiting'] }}</span>
                    @if($r['longest'] !== null)<div class="det">longest {{ $r['longest'] }} days</div>@endif</td>
                <td><span class="big {{ $r['priority'] ? '' : 'zero' }}" @if($r['priority']) style="color:#e0a526" @endif>{{ $r['priority'] }}</span></td>
                <td><span class="big {{ $r['training'] ? '' : 'zero' }}">{{ $r['training'] }}</span>
                    @if($r['training'])<div class="det">{{ $r['mentoring'] }} with a mentor @if($r['leave'])· {{ $r['leave'] }} on leave @endif @if($r['checks'])· <span class="bad">{{ $r['checks'] }} activity check{{ $r['checks'] === 1 ? '' : 's' }} open</span>@endif</div>@endif</td>
                <td><span class="big {{ $r['exam'] ? '' : 'zero' }}">{{ $r['exam'] }}</span>
</td>
                <td><span class="big {{ $r['tasks'] ? '' : 'zero' }}">{{ $r['tasks'] }}</span></td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
</x-vatssa.card>

@if($total['waiting'] || $total['priority'] || $overdue)
    <div class="vt-need mb-4">
        <h6 class="fw-bold mb-2">Where we need you</h6>
        @if($total['priority'])<div><span class="n">{{ $total['priority'] }}</span>on the priority list need a mentor first.</div>@endif
        @if($total['waiting'])<div><span class="n">{{ $total['waiting'] }}</span>waiting for a mentor, the longest for {{ $total['longest'] }} days.</div>@endif
        @if($overdue)<div><span class="n">{{ $overdue }}</span>open task{{ $overdue === 1 ? '' : 's' }} older than a week. <a href="{{ route('vatssa.requests.index') }}">Open Special requests</a></div>@endif
    </div>
@endif
@endsection
