@extends('layouts.app')

@section('title', 'Terminal log entry')

@use('App\Services\VatssaTerminal')

@section('header')
@include('vatssa.terminal._style')
@endsection

@section('content')
<div class="row">
    <div class="col-xl-8 col-lg-12">
        <div class="card shadow mb-4 tl-form">
            <div class="card-body py-1 px-4">
                <div class="tl-row">
                    <span class="tl-label">VATSIM CID</span>
                    <div class="pt-1 d-flex flex-wrap gap-3 align-items-baseline">
                        <span class="fw-bold">{{ $query->cid }}</span>
                        @if($query->member_name)<span class="text-secondary">{{ $query->member_name }}</span>@endif
                        <a class="small" href="{{ route('vatssa.query-user', ['cid' => $query->cid]) }}">Query user</a>
                    </div>
                </div>
                <div class="tl-row">
                    <span class="tl-label">Opened</span>
                    <p class="pt-1">{{ $query->opened_at->toEuropeanDateTime() }} by {{ $query->opener?->name ?? $query->opened_by }} <span class="text-secondary">{{ $query->opened_by }}</span>
                        @if($query->opened_in_error)<span class="badge bg-secondary ms-1">Opened in error</span>@endif
                        @if($query->source === 'import')<span class="text-secondary small ms-1">from the old sheets</span>@endif
                    </p>
                </div>
                @if($query->opened_in_error)
                    <div class="tl-row">
                        <span class="tl-label text-danger">Opened in error</span>
                        <p class="pt-1">{{ $query->opened_in_error_reason ?? 'No explanation recorded.' }}</p>
                    </div>
                @endif
                <div class="tl-row">
                    <span class="tl-label">Reason</span>
                    <div class="pt-1">
                        {{ VatssaTerminal::REASONS[$query->reason] ?? $query->reason }}@if($query->reason === 'other' && $query->reason_other): {{ $query->reason_other }}@endif
                        @if($label = VatssaTerminal::decisionLabel($query))
                            <span class="badge {{ in_array($query->decision, ['approved', 'accepted'], true) ? 'bg-success' : 'bg-danger' }} ms-1">{{ $label }}</span>
                        @endif
                        @if(in_array($query->reason, ['transfer_in', 'visiting'], true) && $query->check_disciplinary)
                            <dl class="row small mt-2 mb-0">
                                <dt class="col-sm-3 fw-normal text-secondary">Disciplinary, 12 months</dt>
                                <dd class="col-sm-9">{{ $query->check_disciplinary === 'none' ? 'None found' : 'Found' }}</dd>
                                @if($query->check_email)
                                    <dt class="col-sm-3 fw-normal text-secondary">Sender email</dt>
                                    <dd class="col-sm-9">{{ $query->check_email === 'yes' ? "Matches the account" : 'Does not match the account' }}</dd>
                                @endif
                                @if($query->requirements)
                                    <dt class="col-sm-3 fw-normal text-secondary">Confirmed</dt>
                                    <dd class="col-sm-9">@foreach($query->requirements as $key)<div>{{ VatssaTerminal::REQUIREMENTS[$query->reason][$key] ?? $key }}</div>@endforeach</dd>
                                @endif
                            </dl>
                        @endif
                        @if($query->reason === 'transfer_in')
                            <dl class="row small mt-2 mb-0">
                                <dt class="col-sm-3 fw-normal text-secondary">Coming from</dt>
                                <dd class="col-sm-9">{{ collect([$query->previous_region, $query->previous_division, $query->previous_subdivision])->filter()->implode(' / ') ?: 'Not recorded' }}</dd>
                                @if($query->decision === 'denied')
                                    <dt class="col-sm-3 fw-normal text-secondary">Why denied</dt>
                                    <dd class="col-sm-9">{{ VatssaTerminal::DENY_REASONS[$query->deny_reason] ?? 'Not recorded' }}@if($query->deny_other): {{ $query->deny_other }}@endif</dd>
                                @endif
                                <dt class="col-sm-3 fw-normal text-secondary">Outcome email</dt>
                                <dd class="col-sm-9">{{ $query->email_sent_at ? 'Sent ' . $query->email_sent_at->toEuropeanDateTime() : 'Not sent from CC' }}</dd>
                            </dl>
                        @endif
                        @if($query->reason === 'visiting' && $query->decision === 'not_accepted')
                            <dl class="row small mt-2 mb-0">
                                <dt class="col-sm-3 fw-normal text-secondary">Why denied</dt>
                                <dd class="col-sm-9">{{ VatssaTerminal::VISIT_DENY_REASONS[$query->deny_reason] ?? 'Not recorded' }}@if($query->deny_other): {{ $query->deny_other }}@endif</dd>
                            </dl>
                        @endif
                    </div>
                </div>
                <div class="tl-row">
                    <span class="tl-label">Done in the terminal</span>
                    <div class="pt-1">
                        @forelse($query->actions as $action)
                            @php($spec = VatssaTerminal::ACTIONS[$action->type] ?? ['label' => $action->type, 'used' => true])
                            <div class="tl-action">
                                <span class="fw-semibold">{{ $spec['label'] }}</span>
                                @if($action->from_value || $action->to_value) {{ $action->from_value }} → {{ $action->to_value }}@endif
                                @if($action->fast_track)<span class="text-secondary"> · fast track</span>@endif
                                @unless($spec['used'])<span class="text-secondary small"> · not normally used</span>@endunless
                                @if($action->comment_code)<div class="tl-comment-text">{{ $action->comment_code }}: {{ $action->comment?->text }}</div>@endif
                                @if($action->comment_text)<div class="tl-comment-text">{{ $action->comment_text }}</div>@endif
                                @if($action->requested_by)<div class="tl-comment-text">Requested by {{ $requesters->get($action->requested_by)?->name }} {{ $action->requested_by }}</div>@endif
                                @if($action->note)<div class="tl-comment-text">{{ $action->note }}</div>@endif
                            </div>
                        @empty
                            <p class="text-secondary">Nothing. The profile was only looked at.</p>
                        @endforelse
                    </div>
                </div>
                @if($query->notes)
                    <div class="tl-row">
                        <span class="tl-label">Notes</span>
                        <p class="pt-1" style="white-space: pre-line">{{ $query->notes }}</p>
                    </div>
                @endif
            </div>
        </div>
    </div>

    <div class="col-xl-4 col-lg-12">
        <h6 class="fw-bold mb-2">Other times {{ $query->cid }} was opened</h6>
        @if($history->isEmpty())
            <p class="text-secondary">None.</p>
        @else
            <table class="table table-sm table-hover mb-4">
                <tbody>
                @foreach($history as $other)
                    <tr><td class="text-nowrap"><a href="{{ route('vatssa.terminal.show', $other) }}">{{ $other->opened_at->toEuropeanDate() }}</a></td><td>@include('vatssa.terminal._reason', ['query' => $other])</td></tr>
                @endforeach
                </tbody>
            </table>
        @endif
        @can('vatssa.terminal.log')
            <a class="btn btn-outline-primary btn-sm" href="{{ route('vatssa.terminal.create', ['cid' => $query->cid]) }}">Log another opening</a>
        @endcan
    </div>
</div>
@endsection
