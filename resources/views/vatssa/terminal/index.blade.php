@extends('layouts.app')

@section('title', 'Terminal log')

@section('content')
<div class="card shadow mb-4">
    <div class="card-header bg-primary py-3 d-flex flex-row align-items-center justify-content-between">
        <h6 class="m-0 fw-bold text-white">Terminal log</h6>
        @can('vatssa.terminal.log')
            <a href="{{ route('vatssa.terminal.create') }}" class="btn btn-light btn-sm"><i class="fas fa-plus"></i> Log a profile opened</a>
        @endcan
    </div>
    <div class="card-body border-bottom">
        <form method="get" class="row g-2 align-items-end">
            <div class="col-sm-3 col-lg-2">
                <label for="fCid" class="form-label small fw-bold mb-1">VATSIM CID or name</label>
                <input id="fCid" name="cid" class="form-control form-control-sm" value="{{ $filters['cid'] ?? '' }}" placeholder="Part of either">
            </div>
            <div class="col-sm-3 col-lg-2">
                <label for="fReason" class="form-label small fw-bold mb-1">Reason</label>
                <select id="fReason" name="reason" class="form-select form-select-sm">
                    <option value="">All</option>
                    @foreach(\App\Services\VatssaTerminal::REASONS as $key => $label)
                        <option value="{{ $key }}" @selected(($filters['reason'] ?? '') === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-sm-3 col-lg-2">
                <label for="fBy" class="form-label small fw-bold mb-1">Opened by</label>
                <select id="fBy" name="opened_by" class="form-select form-select-sm">
                    <option value="">Anyone</option>
                    @foreach($openers as $opener)
                        <option value="{{ $opener->id }}" @selected((int) ($filters['opened_by'] ?? 0) === $opener->id)>{{ $opener->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-sm-3 col-lg-2">
                <label for="fYear" class="form-label small fw-bold mb-1">Year</label>
                <select id="fYear" name="year" class="form-select form-select-sm">
                    <option value="">All</option>
                    @for($y = now()->year; $y >= $firstYear; $y--)
                        <option value="{{ $y }}" @selected((int) ($filters['year'] ?? 0) === $y)>{{ $y }}</option>
                    @endfor
                </select>
            </div>
            <div class="col-auto">
                <button class="btn btn-primary btn-sm">Filter</button>
                @if(array_filter($filters))<a href="{{ route('vatssa.terminal.index') }}" class="btn btn-link btn-sm">Clear</a>@endif
            </div>
        </form>
    </div>
    <div class="card-body {{ $queries->isEmpty() ? '' : 'p-0' }}">
        @if($queries->isEmpty())
            <p class="mb-0">Nothing logged{{ array_filter($filters) ? ' that matches' : ' yet' }}.</p>
        @else
            <div class="table-responsive">
            <table class="table table-sm table-hover table-leftpadded mb-0" width="100%" cellspacing="0">
                <thead class="table-light"><tr><th>Opened</th><th>Member</th><th>Reason</th><th>Actions</th><th>Opened by</th></tr></thead>
                <tbody>
                @foreach($queries as $query)
                    <tr>
                        <td class="text-nowrap"><a href="{{ route('vatssa.terminal.show', $query) }}">{{ $query->opened_at->toEuropeanDate() }}</a></td>
                        <td><a href="{{ route('vatssa.terminal.index', ['cid' => $query->cid]) }}">{{ $query->cid }}</a> <span class="text-muted">{{ $query->member_name }}</span></td>
                        <td>@include('vatssa.terminal._reason')</td>
                        <td>@include('vatssa.terminal._actions')</td>
                        <td>{{ $query->opener?->name ?? $query->opened_by }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            </div>
        @endif
    </div>
    @if($queries->hasPages())
        <div class="card-footer">{{ $queries->links('pagination::bootstrap-5') }}</div>
    @endif
</div>
@endsection
