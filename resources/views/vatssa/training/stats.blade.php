@extends('layouts.app')

@section('title', 'Theory and waiting')

@section('content')
@include('vatssa.theory._style')
@php
    $fmt = fn ($v, $suffix = '') => $v === null ? '–' : $v . $suffix;
    $total = collect($rows)->last(); // "All": every area, pipeline and type together
@endphp
<div class="row">
    <div class="col-xl-12">
        <form method="GET" class="d-flex flex-wrap gap-2 align-items-end mb-3">
            <div><label class="form-label small mb-0">From</label><input type="date" name="from" class="form-control form-control-sm" value="{{ $from->format('Y-m-d') }}"></div>
            <div><label class="form-label small mb-0">To</label><input type="date" name="to" class="form-control form-control-sm" value="{{ $to->format('Y-m-d') }}"></div>
            <button class="btn btn-sm btn-primary">Show</button>
            <div class="btn-group btn-group-sm ms-1">
                @foreach([3 => '3 months', 6 => '6 months', 12 => '12 months'] as $months => $label)
                    <a class="btn btn-outline-secondary" href="?from={{ now()->subMonths($months)->format('Y-m-d') }}&to={{ now()->format('Y-m-d') }}">{{ $label }}</a>
                @endforeach
            </div>
        </form>

        <div class="vt-stats">
            <div class="vt-stat accent"><div class="label">In the Theory stage</div><div class="value">{{ $total['in_theory'] }}</div></div>
            <div class="vt-stat warn"><div class="label">Waiting for a mentor</div><div class="value">{{ $total['waiting_now'] }}</div><div class="hint">Longest {{ $fmt($total['longest_wait'], ' days') }}</div></div>
            <div class="vt-stat"><div class="label">Waited for a mentor</div><div class="value">{{ $fmt($total['historical_wait']) }}<small class="fs-6 vt-muted"> days</small></div><div class="hint">Average, in the period</div></div>
            <div class="vt-stat good"><div class="label">Theory pass rate</div><div class="value">{{ $fmt($total['pass_rate'], '%') }}</div><div class="hint">First try {{ $fmt($total['first_pass_rate'], '%') }}</div></div>
            <div class="vt-stat"><div class="label">CPT first-try pass</div><div class="value">{{ $fmt($total['cpt_first_pass'], '%') }}</div><div class="hint">In the period</div></div>
        </div>

        <div class="card shadow mb-4">
            <div class="card-header bg-primary py-3"><h6 class="m-0 fw-bold text-white">Per pipeline, all areas and training types</h6></div>
            <div class="card-body p-0">
                <div class="table-responsive">
                <table class="table table-sm table-hover table-leftpadded mb-0 small">
                    <thead class="table-light">
                        <tr><th>Pipeline</th>
                            <th title="Open trainings whose theory is not done">In theory</th>
                            <th title="Students who attempted and passed">Pass rate</th>
                            <th title="First attempts that passed">1st-try pass</th>
                            <th>Attempts per pass</th>
                            <th title="Training created to theory passed">Days to pass</th>
                            <th>Extra attempts</th>
                            <th>Waiting now</th><th>Longest (days)</th><th>Average now (days)</th>
                            <th title="Queue date to the start of Active training, for trainings started in the period">Waited for a mentor (days)</th>
                            <th>Active</th><th>Per mentor</th>
                            <th title="Reports per completed training">Sessions to rating</th>
                            <th title="First CPT per training that passed">CPT 1st-try pass</th></tr>
                    </thead>
                    <tbody>
                    @foreach($rows as $r)
                        <tr class="{{ $loop->last ? 'fw-semibold table-light' : '' }}">
                            <td>{{ $r['pipeline'] }}</td>
                            <td>{{ $r['in_theory'] }}</td>
                            <td>{{ $fmt($r['pass_rate'], '%') }}</td><td>{{ $fmt($r['first_pass_rate'], '%') }}</td>
                            <td>{{ $fmt($r['attempts_per_pass']) }}</td><td>{{ $fmt($r['days_to_pass']) }}</td>
                            <td>{{ $r['attempts_granted'] }}</td>
                            <td>{{ $r['waiting_now'] }}</td><td>{{ $fmt($r['longest_wait']) }}</td><td>{{ $fmt($r['average_wait_now']) }}</td>
                            <td>{{ $fmt($r['historical_wait']) }}</td>
                            <td>{{ $r['active'] }}</td><td>{{ $fmt($r['per_mentor']) }}</td>
                            <td>{{ $fmt($r['sessions_to_rating']) }}</td><td>{{ $fmt($r['cpt_first_pass'], '%') }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
                </div>
                <p class="text-muted small m-2">"Average now" counts only people still waiting. "Historical wait" counts everyone who got a mentor in the last 12 months.</p>
            </div>
        </div>
    </div>

    <div class="col-xl-6">
        <div class="card shadow mb-4">
            <div class="card-header bg-primary py-3"><h6 class="m-0 fw-bold text-white">Closures in the period</h6></div>
            <div class="card-body {{ $closures->isEmpty() ? '' : 'p-0' }}">
                @if($closures->isEmpty())<p class="mb-0">None</p>@else
                <table class="table table-sm table-leftpadded mb-0 small">
                    <thead class="table-light"><tr><th>Closed by</th><th>Reason</th><th>Count</th></tr></thead>
                    <tbody>@foreach($closures as $c)<tr><td>{{ \App\Helpers\TrainingStatus::from((int) $c->status)->label() }}</td><td>{{ $c->reason ?: '–' }}</td><td>{{ $c->n }}</td></tr>@endforeach</tbody>
                </table>@endif
            </div>
        </div>
        <div class="card shadow mb-4">
            <div class="card-header bg-primary py-3"><h6 class="m-0 fw-bold text-white">Theory overrides in the period</h6></div>
            <div class="card-body {{ $overrides->isEmpty() ? '' : 'p-0' }}">
                @if($overrides->isEmpty())<p class="mb-0">None</p>@else
                <table class="table table-sm table-leftpadded mb-0 small">
                    <thead class="table-light"><tr><th>Staff</th><th>Set to</th><th>Count</th></tr></thead>
                    <tbody>@foreach($overrides as $o)<tr><td>{{ \App\Models\User::find($o->theory_state_by)?->name ?? $o->theory_state_by }}</td><td>{{ \App\Models\VatssaTrainingMeta::label($o->theory_state) }}</td><td>{{ $o->n }}</td></tr>@endforeach</tbody>
                </table>@endif
            </div>
        </div>
    </div>

    <div class="col-xl-6">
        <div class="card shadow mb-4">
            <div class="card-header bg-primary py-3"><h6 class="m-0 fw-bold text-white">Quarter report: Q{{ $quarter['quarter'] }} {{ $quarter['year'] }}</h6></div>
            <div class="card-body">
                <form method="GET" class="d-flex gap-2 mb-3">
                    <input type="hidden" name="from" value="{{ $from->format('Y-m-d') }}"><input type="hidden" name="to" value="{{ $to->format('Y-m-d') }}">
                    <select name="quarter" class="form-select form-select-sm w-auto">@for($q = 1; $q <= 4; $q++)<option value="{{ $q }}" @selected($q == $quarter['quarter'])>Q{{ $q }}</option>@endfor</select>
                    <input type="number" name="year" class="form-control form-control-sm w-auto" value="{{ $quarter['year'] }}" min="2020" max="{{ now()->year }}">
                    <button class="btn btn-sm btn-primary">Show</button>
                </form>
                <table class="table table-sm mb-0 small">
                    <tr><td>Training sessions (reports)</td><td>{{ $quarter['sessions'] }}</td></tr>
                    <tr><td>Theory passes</td><td>{{ $quarter['theory_passes'] }}</td></tr>
                    <tr><td>CPTs</td><td>{{ $quarter['cpts'] }} ({{ $quarter['cpt_passes'] }} passed)</td></tr>
                    <tr><td>Solo endorsements issued</td><td>{{ $quarter['solos'] }}</td></tr>
                    <tr><td>Trainings completed</td><td>{{ $quarter['completed'] }}</td></tr>
                    <tr><td>Trainings closed without completing</td><td>{{ $quarter['closed'] }}</td></tr>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection
