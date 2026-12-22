@extends('layouts.app')

@section('title', 'Membership statistics')

@section('title-flex')
    <div class="d-flex align-items-center gap-2 small">
        @if($year > $firstYear)<a class="btn btn-sm btn-outline-secondary" href="{{ route('vatssa.terminal.stats', ['year' => $year - 1]) }}" aria-label="Previous year">&lsaquo; {{ $year - 1 }}</a>@endif
        <span class="fw-bold px-1">{{ $year }}</span>
        @if($year < now()->year)<a class="btn btn-sm btn-outline-secondary" href="{{ route('vatssa.terminal.stats', ['year' => $year + 1]) }}" aria-label="Next year">{{ $year + 1 }} &rsaquo;</a>@endif
    </div>
@endsection

@use('App\Services\VatssaTerminal')

@section('content')
{{-- VATSSA (16 Dec): built like Reports, Pipeline overview. Joins, leaves and rating changes from the division list
     (saved nightly, compared per half month); transfers, visits and upgrades from the Terminal log. --}}
@include('vatssa.theory._style')
<style>
    .vt-flow { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: .75rem; margin-bottom: 1.25rem; }
    .vt-flow .st { border: 1px solid var(--bs-border-color); border-radius: .75rem; padding: 1rem 1.1rem; background: var(--bs-body-bg); }
    .vt-flow .st.hot { border-color: #e0a526; }
    .vt-flow .lbl { font-size: .72rem; letter-spacing: .08em; text-transform: uppercase; color: var(--bs-secondary-color); }
    .vt-flow .num { font-size: 2.6rem; font-weight: 700; line-height: 1.1; font-variant-numeric: tabular-nums; }
    .vt-flow .st.hot .num { color: #e0a526; }
    .vt-flow .sub { font-size: .85rem; color: var(--bs-secondary-color); }
    .tl-q th, .tl-q td { text-align: center; font-variant-numeric: tabular-nums; }
    .tl-q th[scope=row] { text-align: left; font-weight: 600; text-transform: none; letter-spacing: 0; font-size: .9rem; white-space: nowrap; }
    .tl-q tbody td { font-size: 1.05rem; }
    .tl-q .now { background: color-mix(in srgb, #0197b0 9%, transparent); }
    .tl-q .later { color: var(--bs-secondary-color); opacity: .45; }
    .tl-q .sum { font-weight: 700; border-left: 2px solid var(--bs-border-color); }
    .tl-q .sumrow td, .tl-q .sumrow th { font-weight: 700; border-top: 2px solid var(--bs-border-color); }
    .tl-q .subrow th { padding-left: 1.5rem; font-weight: 400; color: var(--bs-secondary-color); }
    .tl-q .subrow td { font-size: .9rem; color: var(--bs-secondary-color); }
    .tl-q .alert { color: #e0a526; font-weight: 700; }
    @media (max-width: 900px) { .vt-flow { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
</style>

@php
    $q = $quarter;
    $upgradesNow = collect($upgrades)->sum(fn ($v) => $v[$q]);
@endphp

<p class="vt-muted mb-3">Q{{ $q }} {{ $year }} at a glance. Members, joins and leaves come from the division list, saved every night and compared per half month; transfers, visits and upgrades from the Terminal log.</p>

<div class="vt-flow">
    <div class="st"><div class="lbl">Division members</div><div class="num">{{ $latest?->member_count ?? '-' }}</div><div class="sub">{{ $latest ? 'On the list, ' . $latest->taken_at->toEuropeanDate() : 'No division list yet' }}</div></div>
    <div class="st"><div class="lbl">Joined, Q{{ $q }}</div><div class="num">{{ $members['joined'][$q] }}</div><div class="sub">{{ $members['transfers'][$q] }} by transfer</div></div>
    <div class="st"><div class="lbl">Left, Q{{ $q }}</div><div class="num">{{ $members['left'][$q] }}</div><div class="sub">Off the division list</div></div>
    <div class="st"><div class="lbl">Rating upgrades, Q{{ $q }}</div><div class="num">{{ $upgradesNow }}</div><div class="sub">Logged in the terminal</div></div>
    <div class="st {{ $members['flagged'][$q] ? 'hot' : '' }}"><div class="lbl">Not in the log, Q{{ $q }}</div><div class="num">{{ $members['flagged'][$q] }}</div><div class="sub">Rating changes nobody logged</div></div>
</div>

<div class="row">
    <div class="col-xl-7">
        <x-vatssa.card title="Division members" icon="fa-users">
            @include('vatssa.terminal._quarters', [
                'rows' => [
                    'Members at quarter end' => $members['members'],
                    'Joined' => $members['joined'],
                    'by transfer' => $members['transfers'],
                    'Left' => $members['left'],
                    'Rating changes by VATSSA' => $members['ratings'],
                    'not in the log' => $members['flagged'],
                ],
                'notSummed' => ['Members at quarter end'],
                'sub' => ['by transfer', 'not in the log'],
                'alert' => ['not in the log'],
            ])
        </x-vatssa.card>
    </div>
    <div class="col-xl-5">
        <x-vatssa.card title="Rating upgrades" icon="fa-arrow-up">
            @include('vatssa.terminal._quarters', ['rows' => $upgrades, 'sumRow' => true])
        </x-vatssa.card>
    </div>
</div>

<div class="row">
    <div class="col-xl-6">
        <x-vatssa.card title="Suspended and inactive" icon="fa-user-clock">
            @include('vatssa.terminal._quarters', ['rows' => $status, 'sumRow' => true])
            <p class="vt-muted small m-3">VATSIM makes these changes itself, so they never count as "not in the log". Inactive members stay on the division list.</p>
        </x-vatssa.card>
    </div>
    <div class="col-xl-6">
<x-vatssa.card title="Handled in the terminal" icon="fa-terminal">
    @include('vatssa.terminal._quarters', [
        'rows' => $requests,
        'sub' => [],
        'alert' => ['Opened in error'],
    ])
</x-vatssa.card>
    </div>
</div>

<div class="row">
    <div class="col-xl-6">
        <x-vatssa.card title="Transfers in, by previous division" icon="fa-right-to-bracket" :count="$transferFrom->sum()">
            @if($transferFrom->isEmpty())
                <p class="vt-muted m-3">No accepted transfers in {{ $year }}.</p>
            @else
                <table class="table vt-table mb-0"><tbody>
                    @foreach($transferFrom as $division => $total)
                        <tr><td class="fw-bold">{{ $division }}</td><td style="width: 60%"><div class="vt-bar"><span style="width: {{ round($total / max($transferFrom->max(), 1) * 100) }}%"></span></div></td><td class="text-end">{{ $total }}</td></tr>
                    @endforeach
                </tbody></table>
            @endif
        </x-vatssa.card>
    </div>
    <div class="col-xl-6">
        <x-vatssa.card title="Why transfers were denied" icon="fa-ban" :count="$denyReasons->sum()">
            @if($denyReasons->isEmpty())
                <p class="vt-muted m-3">No denied transfers in {{ $year }}.</p>
            @else
                <table class="table vt-table mb-0"><tbody>
                    @foreach($denyReasons as $reason => $total)
                        <tr><td>{{ VatssaTerminal::DENY_REASONS[$reason] ?? 'Not recorded' }}</td><td class="text-end fw-bold">{{ $total }}</td></tr>
                    @endforeach
                </tbody></table>
            @endif
        </x-vatssa.card>
    </div>
</div>

<x-vatssa.card title="Division list, per half month" icon="fa-calendar-days" :count="$periods->count()" collapsible>
    @if($periods->isEmpty())
        <p class="vt-muted m-3">No two snapshots in {{ $year }} to compare yet. The list is saved every night after the morning pull.</p>
    @else
        <div class="table-responsive"><table class="table vt-table mb-0">
            <thead class="table-light"><tr><th>Period</th><th class="text-end">Members</th><th class="text-end">Joined</th><th class="text-end">Left</th><th class="text-end">Rating changes</th><th class="text-end">Suspended / inactive</th><th class="text-end">Not in the log</th></tr></thead>
            <tbody>
            @foreach($periods as $period)
                <tr>
                    <td><a href="{{ route('vatssa.terminal.stats.period', $period['snapshot']) }}">{{ $period['before']->taken_at->toEuropeanDate() }} to {{ $period['snapshot']->taken_at->toEuropeanDate() }}</a>@if($loop->first && \App\Services\VatssaRosterChanges::halfStart($period['snapshot']->taken_at)->lt($period['snapshot']->taken_at->copy()->startOfDay())) <span class="vt-pill muted ms-1">so far</span>@endif</td>
                    <td class="text-end">{{ $period['snapshot']->member_count }}</td>
                    <td class="text-end">{{ $period['joined'] ?: '-' }}</td>
                    <td class="text-end">{{ $period['left'] ?: '-' }}</td>
                    <td class="text-end">{{ $period['ratings'] ?: '-' }}</td>
                    <td class="text-end">{{ $period['status'] ?: '-' }}</td>
                    <td class="text-end">@if($period['flagged'])<span class="badge" style="background:#e83e8c">{{ $period['flagged'] }}</span>@else - @endif</td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
    @endif
</x-vatssa.card>
@endsection
