@extends('layouts.app')

@section('title', 'Division changes')

@section('content')
<p><a href="{{ route('vatssa.terminal.stats') }}">← Membership statistics</a></p>
<h4 class="mb-3">{{ $before->taken_at->toEuropeanDate() }} to {{ $snapshot->taken_at->toEuropeanDate() }}</h4>
<div class="row">
    <div class="col-xl-4 col-lg-12">
        <div class="card shadow mb-4">
            <div class="card-header bg-primary py-3"><h6 class="m-0 fw-bold text-white">Rating changes ({{ $ratings->count() }})</h6></div>
            <div class="card-body {{ $ratings->isEmpty() ? '' : 'p-0' }}">
                @if($ratings->isEmpty())<p class="mb-0">None.</p>@else
                <table class="table table-sm table-leftpadded mb-0"><tbody>
                @foreach($ratings->sortByDesc('flagged') as $row)
                    <tr class="{{ $row['flagged'] ? 'table-danger' : '' }}">
                        <td><a href="{{ route('vatssa.query-user', ['cid' => $row['cid']]) }}">{{ $row['cid'] }}</a></td>
                        <td>{{ $row['from'] }} → {{ $row['to'] }}</td>
                        <td>@if($row['logged'])<span class="text-success">In the log</span>@elseif($row['flagged'])<span class="badge" style="background:#e83e8c">Not in the log</span>@else<span class="text-muted">VATSIM's own change</span>@endif</td>
                    </tr>
                @endforeach
                </tbody></table>@endif
            </div>
        </div>
    </div>
    <div class="col-xl-4 col-lg-6">
        <div class="card shadow mb-4">
            <div class="card-header bg-primary py-3"><h6 class="m-0 fw-bold text-white">Joined ({{ $joined->count() }})</h6></div>
            <div class="card-body {{ $joined->isEmpty() ? '' : 'p-0' }}">
                @if($joined->isEmpty())<p class="mb-0">None.</p>@else
                <table class="table table-sm table-leftpadded mb-0"><tbody>
                @foreach($joined->sortBy('transfer_from') as $row)
                    <tr><td><a href="{{ route('vatssa.query-user', ['cid' => $row['cid']]) }}">{{ $row['cid'] }}</a></td><td>{{ $row['rating'] }}</td>
                        <td>@if($row['transfer_from'])Transfer from {{ $row['transfer_from'] }}@else<span class="text-muted">No transfer logged</span>@endif</td></tr>
                @endforeach
                </tbody></table>@endif
            </div>
        </div>
    </div>
    <div class="col-xl-4 col-lg-6">
        <div class="card shadow mb-4">
            <div class="card-header bg-primary py-3"><h6 class="m-0 fw-bold text-white">Left ({{ $left->count() }})</h6></div>
            <div class="card-body {{ $left->isEmpty() ? '' : 'p-0' }}">
                @if($left->isEmpty())<p class="mb-0">None.</p>@else
                <table class="table table-sm table-leftpadded mb-0"><tbody>
                @foreach($left->sortBy('went_to') as $row)
                    <tr><td><a href="{{ route('vatssa.query-user', ['cid' => $row['cid']]) }}">{{ $row['cid'] }}</a></td><td>{{ $row['rating'] }}</td><td>{{ $row['went_to'] }}</td></tr>
                @endforeach
                </tbody></table>@endif
            </div>
        </div>
    </div>
</div>
@endsection
