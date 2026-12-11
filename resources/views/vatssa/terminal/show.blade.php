@extends('layouts.app')

@section('title', 'Terminal log entry')

@use('App\Services\VatssaTerminal')

@section('content')
<div class="row">
    <div class="col-xl-7 col-lg-12">
        <div class="card shadow mb-4">
            <div class="card-header bg-primary py-3 d-flex justify-content-between align-items-center">
                <h6 class="m-0 fw-bold text-white">{{ $query->cid }} {{ $query->member_name }}</h6>
                <a class="btn btn-light btn-sm" href="{{ route('vatssa.query-user', ['cid' => $query->cid]) }}">Query user</a>
            </div>
            <div class="card-body">
                <dl class="row mb-0">
                    <dt class="col-sm-4">Opened</dt>
                    <dd class="col-sm-8">{{ $query->opened_at->toEuropeanDateTime() }} by {{ $query->opener?->name ?? $query->opened_by }} ({{ $query->opened_by }})</dd>
                    <dt class="col-sm-4">Reason</dt>
                    <dd class="col-sm-8">@include('vatssa.terminal._reason')</dd>
                    @if($query->reason === 'transfer_in')
                        <dt class="col-sm-4">Coming from</dt>
                        <dd class="col-sm-8">{{ collect([$query->previous_region, $query->previous_division, $query->previous_subdivision])->filter()->implode(' / ') ?: 'Not recorded' }}</dd>
                        @if($query->decision === 'denied')
                            <dt class="col-sm-4">Why denied</dt>
                            <dd class="col-sm-8">{{ VatssaTerminal::DENY_REASONS[$query->deny_reason] ?? 'Not recorded' }}@if($query->deny_other): {{ $query->deny_other }}@endif</dd>
                        @endif
                        <dt class="col-sm-4">Outcome email</dt>
                        <dd class="col-sm-8">{{ $query->email_sent_at ? 'Sent ' . $query->email_sent_at->toEuropeanDateTime() : 'Not sent from CC' }}</dd>
                    @endif
                    @if($query->notes)
                        <dt class="col-sm-4">Notes</dt>
                        <dd class="col-sm-8" style="white-space: pre-line">{{ $query->notes }}</dd>
                    @endif
                    @if($query->source === 'import')
                        <dt class="col-sm-4">Source</dt>
                        <dd class="col-sm-8">Imported from the old sheets</dd>
                    @endif
                </dl>
            </div>
        </div>

        <div class="card shadow mb-4">
            <div class="card-header bg-primary py-3"><h6 class="m-0 fw-bold text-white">What was done in the terminal</h6></div>
            <div class="card-body {{ $query->actions->isEmpty() ? '' : 'p-0' }}">
                @if($query->actions->isEmpty())
                    <p class="mb-0">Nothing: the profile was only looked at.</p>
                @else
                    <table class="table table-sm table-leftpadded mb-0">
                        <tbody>
                        @foreach($query->actions as $action)
                            @php($spec = VatssaTerminal::ACTIONS[$action->type] ?? ['label' => $action->type, 'used' => true])
                            <tr>
                                <td class="fw-bold text-nowrap">{{ $spec['label'] }}@unless($spec['used'])<br><span class="badge bg-warning text-dark">Not normally used</span>@endunless</td>
                                <td>
                                    @if($action->comment_code)<div><strong>{{ $action->comment_code }}</strong> {{ $action->comment?->text }}</div>@endif
                                    @if($action->from_value || $action->to_value)<div>{{ $action->from_value }} → {{ $action->to_value }}@if($action->fast_track) <span class="badge bg-info text-dark">Fast track</span>@endif</div>@endif
                                    @if($action->requested_by)<div class="text-muted">Requested by {{ $requesters->get($action->requested_by)?->name }} ({{ $action->requested_by }})</div>@endif
                                    @if($action->note)<div class="text-muted">{{ $action->note }}</div>@endif
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                @endif
            </div>
        </div>
    </div>

    <div class="col-xl-5 col-lg-12">
        <div class="card shadow mb-4">
            <div class="card-header bg-primary py-3"><h6 class="m-0 fw-bold text-white">Other times {{ $query->cid }} was opened</h6></div>
            <div class="card-body {{ $history->isEmpty() ? '' : 'p-0' }}">
                @if($history->isEmpty())
                    <p class="mb-0">None.</p>
                @else
                    <table class="table table-sm table-hover table-leftpadded mb-0">
                        <tbody>
                        @foreach($history as $query)
                            <tr><td class="text-nowrap"><a href="{{ route('vatssa.terminal.show', $query) }}">{{ $query->opened_at->toEuropeanDate() }}</a></td><td>@include('vatssa.terminal._reason')</td></tr>
                        @endforeach
                        </tbody>
                    </table>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection
