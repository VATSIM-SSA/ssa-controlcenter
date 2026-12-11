@extends('layouts.app')

@section('title', 'Membership statistics')

@use('App\Services\VatssaTerminal')

@section('content')
<div class="card shadow mb-4">
    <div class="card-header bg-primary py-3"><h6 class="m-0 fw-bold text-white">Division list, 1st and 15th of each month</h6></div>
    <div class="card-body {{ $periods->count() < 2 ? '' : 'p-0' }}">
        @if($periods->isEmpty())
            <p class="mb-0">No snapshot yet. The first is taken on the next 1st or 15th, after the morning division pull.</p>
        @else
            <div class="table-responsive">
            <table class="table table-sm table-hover table-leftpadded mb-0">
                <thead class="table-light"><tr><th>Period</th><th>Members</th><th>Joined</th><th>of which transfers in</th><th>Left</th><th>Rating changes</th><th>Not in the log</th></tr></thead>
                <tbody>
                @foreach($periods as $period)
                    <tr>
                        @if($period['before'])
                            <td class="text-nowrap"><a href="{{ route('vatssa.terminal.stats.period', $period['snapshot']) }}">{{ $period['before']->taken_at->toEuropeanDate() }} to {{ $period['snapshot']->taken_at->toEuropeanDate() }}</a></td>
                            <td>{{ $period['snapshot']->member_count }}</td>
                            <td>{{ $period['joined'] }}</td>
                            <td>{{ $period['transfers'] }}</td>
                            <td>{{ $period['left'] }}</td>
                            <td>{{ $period['ratings'] }}</td>
                            <td>@if($period['flagged'])<span class="badge" style="background:#e83e8c">{{ $period['flagged'] }}</span>@else 0 @endif</td>
                        @else
                            <td>{{ $period['snapshot']->taken_at->toEuropeanDate() }} <span class="text-muted">(first snapshot)</span></td>
                            <td>{{ $period['snapshot']->member_count }}</td>
                            <td colspan="5" class="text-muted">Nothing to compare with</td>
                        @endif
                    </tr>
                @endforeach
                </tbody>
            </table>
            </div>
        @endif
    </div>
</div>

<div class="row">
    <div class="col-xl-4 col-lg-6">
        <div class="card shadow mb-4">
            <div class="card-header bg-primary py-3"><h6 class="m-0 fw-bold text-white">Transfers in</h6></div>
            <div class="card-body">
                <p class="mb-2"><strong>{{ $transferTotals->get('approved', 0) }}</strong> approved, <strong>{{ $transferTotals->get('denied', 0) }}</strong> denied</p>
                @if($denyReasons->isNotEmpty())
                    <div class="small text-muted mb-1">Why denied</div>
                    <ul class="mb-3">@foreach($denyReasons as $reason => $total)<li>{{ VatssaTerminal::DENY_REASONS[$reason] ?? 'Not recorded' }}: {{ $total }}</li>@endforeach</ul>
                @endif
                @if($transferFrom->isNotEmpty())
                    <div class="small text-muted mb-1">Approved, by previous division</div>
                    <table class="table table-sm mb-0"><tbody>@foreach($transferFrom as $division => $total)<tr><td>{{ $division }}</td><td class="text-end">{{ $total }}</td></tr>@endforeach</tbody></table>
                @endif
            </div>
        </div>
    </div>
    <div class="col-xl-8 col-lg-6">
        <div class="card shadow mb-4">
            <div class="card-header bg-primary py-3"><h6 class="m-0 fw-bold text-white">Profiles opened, by month</h6></div>
            <div class="card-body {{ $byMonth->isEmpty() ? '' : 'p-0' }}">
                @if($byMonth->isEmpty())
                    <p class="mb-0">Nothing logged yet.</p>
                @else
                    <div class="table-responsive">
                    <table class="table table-sm table-leftpadded mb-0">
                        <thead class="table-light"><tr><th>Month</th>@foreach(VatssaTerminal::REASONS as $label)<th class="text-end">{{ $label }}</th>@endforeach<th class="text-end">Total</th></tr></thead>
                        <tbody>
                        @foreach($byMonth as $month => $counts)
                            <tr><td>{{ $month }}</td>@foreach(VatssaTerminal::REASONS as $key => $label)<td class="text-end">{{ $counts->get($key, 0) ?: '' }}</td>@endforeach<td class="text-end fw-bold">{{ $counts->sum() }}</td></tr>
                        @endforeach
                        </tbody>
                    </table>
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection
