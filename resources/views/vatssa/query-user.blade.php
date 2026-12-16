@extends('layouts.app')

@section('title', 'Query user')

@section('content')
<div class="row">
    <div class="col-xl-6 col-lg-12">
        <div class="card shadow mb-4">
            <div class="card-header bg-primary py-3"><h6 class="m-0 fw-bold text-white">Query user</h6></div>
            <div class="card-body">
                <form method="get" class="d-flex gap-2 mb-3">
                    <label for="qCid" class="visually-hidden">VATSIM CID</label>
                    <input id="qCid" name="cid" inputmode="numeric" class="form-control @error('cid') is-invalid @enderror" placeholder="VATSIM CID" value="{{ old('cid', $cid) }}" autofocus>
                    <button class="btn btn-primary text-nowrap">Look up</button>
                </form>
                @error('cid')<div class="text-danger small mb-2">{{ $message }}</div>@enderror
                <p class="small text-muted mb-0">Public VATSIM data, fetched live and kept for 10 minutes.</p>
            </div>
            @if($result)
                <div class="card-body border-top">
                    @switch($result['status'])
                        @case('found')
                            @php($m = $result['member'])
                            <table class="table table-sm mb-0">
                                <tbody>
                                <tr><th style="width: 45%">VATSIM CID</th><td>{{ $m['cid'] }}</td></tr>
                                <tr><th>Region</th><td>{{ $m['region'] ?? '-' }}</td></tr>
                                <tr><th>Division</th><td>@if($m['division'] === config('app.owner_code'))<span class="badge bg-success">{{ $m['division'] }}</span>@else{{ $m['division'] ?? '-' }}@endif</td></tr>
                                <tr><th>Subdivision</th><td>{{ $m['subdivision'] ?? '-' }}</td></tr>
                                <tr><th>ATC rating</th><td>{{ $m['rating'] ?? '-' }}</td></tr>
                                <tr><th>Pilot rating</th><td>{{ $m['pilot_rating'] ?? '-' }}</td></tr>
                                <tr><th>Military rating</th><td>{{ $m['military_rating'] ?? '-' }}</td></tr>
                                <tr><th>Suspended until</th><td>{{ $m['suspended_until'] ? \Illuminate\Support\Carbon::parse($m['suspended_until'])->toEuropeanDateTime() : '-' }}</td></tr>
                                <tr><th>Registered</th><td>{{ $m['registered'] ? \Illuminate\Support\Carbon::parse($m['registered'])->toEuropeanDateTime() : '-' }}</td></tr>
                                <tr><th>Last rating change</th><td>{{ $m['last_rating_change'] ? \Illuminate\Support\Carbon::parse($m['last_rating_change'])->toEuropeanDateTime() : '-' }}</td></tr>
                                </tbody>
                            </table>
                            <p class="small text-muted mt-2 mb-0">Fetched {{ \Illuminate\Support\Carbon::parse($result['fetched_at'])->diffForHumans() }}.</p>
                            @break
                        @case('missing')
                            <p class="mb-0">VATSIM has no member with ID {{ $cid }}.</p>
                            @break
                        @case('wait')
                            <p class="mb-0 text-warning">VATSIM has asked Control Center to slow down. Try again in a few minutes.</p>
                            @break
                        @default
                            <p class="mb-0 text-danger">VATSIM did not answer. Try again shortly.</p>
                    @endswitch
                </div>
            @endif
        </div>
    </div>

    @if($terminal !== null)
        <div class="col-xl-6 col-lg-12">
            <div class="card shadow mb-4">
                <div class="card-header bg-primary py-3 d-flex justify-content-between align-items-center">
                    <h6 class="m-0 fw-bold text-white">Terminal log for {{ $cid }}</h6>
                    @can('vatssa.terminal.log')
                        <a class="btn btn-light btn-sm" href="{{ route('vatssa.terminal.create', ['cid' => $cid]) }}">Log a profile opened</a>
                    @endcan
                </div>
                <div class="card-body {{ $terminal->isEmpty() ? '' : 'p-0' }}">
                    @if($terminal->isEmpty())
                        <p class="mb-0">Never opened in the terminal.</p>
                    @else
                        <table class="table table-sm table-hover table-leftpadded mb-0"><tbody>
                        @foreach($terminal as $query)
                            <tr><td class="text-nowrap"><a href="{{ route('vatssa.terminal.show', $query) }}">{{ $query->opened_at->toEuropeanDate() }}</a></td>
                                <td>@include('vatssa.terminal._reason')</td><td>@include('vatssa.terminal._actions')</td></tr>
                        @endforeach
                        </tbody></table>
                    @endif
                </div>
            </div>
        </div>
    @endif
</div>
@endsection
