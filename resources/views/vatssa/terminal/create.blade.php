@extends('layouts.app')

@section('title', 'Log a profile opened')

@use('App\Services\VatssaTerminal')
@php
    $oldActions = old('actions', []);
    $oldRating = old('rating', []);
@endphp

@section('header')
@include('vatssa.terminal._style')
<style>
    .tl-step[hidden], .tl-final[hidden] { display: none !important; }
    .tl-step .tl-summary { padding-top: .35rem; }
    .tl-step.is-active .tl-summary, .tl-step.is-done .tl-body { display: none; }
    .tl-step.is-done .tl-label { color: var(--bs-secondary-color); font-weight: 500; }
    .tl-change { font-size: .875rem; margin-left: .75rem; }
    .tl-next { margin-top: 1.1rem; }
    .tl-hint { font-size: .875rem; color: var(--bs-secondary-color); }
    .tl-actions { max-width: 46rem; }
    .tl-arow { display: grid; grid-template-columns: 10.5rem 1fr 2rem; gap: .25rem 1rem; padding: .75rem 0; align-items: start; border-top: 1px solid var(--bs-border-color-translucent); }
    .tl-arow.is-first { border-top: 0; padding-top: .2rem; }
    .tl-aname { font-weight: 600; padding-top: .25rem; }
    .tl-remove { font-size: 1.25rem; line-height: 1; padding: .15rem .4rem; text-decoration: none; }
    .tl-error-toggle .btn { font-size: .875rem; }
    .tl-error-panel { max-width: 40rem; padding: .9rem 1rem; border: 1px solid var(--bs-danger); }
    .tl-checks { max-width: 40rem; }
    .tl-check { display: flex; justify-content: space-between; align-items: center; gap: 1rem; padding: .4rem 0; border-bottom: 1px solid var(--bs-border-color-translucent); }
    .tl-reqs { max-width: 40rem; }
    .tl-reqs .form-check { margin-bottom: .3rem; }
    @media (max-width: 767.98px) { .tl-arow { grid-template-columns: 1fr 2rem; } }
</style>
@endsection

@section('content')
<form method="post" action="{{ route('vatssa.terminal.store') }}" id="terminalForm" class="tl-form" novalidate data-has-errors="{{ $errors->any() ? '1' : '0' }}">@csrf
<div class="card shadow mb-4">
    <div class="card-body py-1 px-4">
        @if($errors->any())
            <div class="alert alert-danger mt-3 mb-1">Check the fields marked below.</div>
        @endif

        {{-- 1. Whose profile --}}
        <section class="tl-row tl-step" data-step="member">
            <span class="tl-label">VATSIM CID</span>
            <div>
                <div class="tl-summary"><span data-summary></span><a href="#" class="tl-change" data-change>Change</a></div>
                <div class="tl-body">
                    <div class="d-flex flex-wrap gap-3 align-items-center">
                        <div>
                            <input id="cid" name="cid" inputmode="numeric" aria-label="VATSIM CID" class="form-control @error('cid') is-invalid @enderror" style="width: 11rem" value="{{ old('cid', $cid) }}" required autofocus>
                            <div class="invalid-feedback">@error('cid'){{ $message }}@else Six to eight digits.@enderror</div>
                        </div>
                        <div class="tl-error-toggle">
                            <input type="hidden" name="opened_in_error" value="0">
                            <input type="checkbox" class="btn-check" name="opened_in_error" value="1" id="opened_in_error" autocomplete="off" @checked(old('opened_in_error') === '1')>
                            <label class="btn btn-outline-danger" for="opened_in_error">Opened in error</label>
                        </div>
                    </div>
                    <div class="tl-error-panel mt-3" data-error-panel @unless(old('opened_in_error') === '1') hidden @endunless>
                        <p class="fw-bold mb-1">Opened in error is serious.</p>
                        <p class="mb-2">A member's profile may only be opened for a reason on this form. Tick this only if you opened the wrong profile, or opened one without a reason. It is still logged: what you write below goes into the terminal comment, which VATSIM Membership can read, and into this log, which VATSSA Leadership reviews. Tell VATSSA Leadership yourself as well.</p>
                        <label for="opened_in_error_reason" class="form-label small mb-1">What happened, exactly?</label>
                        <textarea id="opened_in_error_reason" name="opened_in_error_reason" rows="2" class="form-control @error('opened_in_error_reason') is-invalid @enderror" maxlength="500"
                                  placeholder="e.g. typed 1768272 instead of 1768227 while checking a transfer request">{{ old('opened_in_error_reason') }}</textarea>
                        @error('opened_in_error_reason')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    @if($memberName)<p class="tl-hint mt-2 mb-0">{{ $memberName }}</p>@endif
                    <p class="tl-hint mt-2 mb-0" data-when-line>Opened now ({{ now()->format('d/m/Y H:i') }}z). <a href="#" data-when-change>Change the time</a></p>
                    <div class="mt-2" data-when-box @unless(old('opened_at') || $errors->has('opened_at')) hidden @endunless>
                        <label for="opened_at" class="form-label small text-secondary mb-1">Opened at (UTC)</label>
                        <input id="opened_at" name="opened_at" type="datetime-local" class="form-control @error('opened_at') is-invalid @enderror" style="width: 15rem"
                               value="{{ old('opened_at') }}" max="{{ now()->addMinute()->format('Y-m-d\TH:i') }}">
                        @error('opened_at')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <button type="button" class="btn btn-primary tl-next" data-next>Continue</button>
                </div>
            </div>
        </section>

        {{-- 2. Why --}}
        <section class="tl-row tl-step" data-step="reason">
            <span class="tl-label">Why</span>
            <div>
                <div class="tl-summary"><span data-summary></span><a href="#" class="tl-change" data-change>Change</a></div>
                <div class="tl-body">
                    <div class="btn-group flex-wrap" role="group" aria-label="Why was the profile opened?">
                        @foreach(VatssaTerminal::REASONS as $key => $label)
                            <input type="radio" class="btn-check" name="reason" id="reason_{{ $key }}" value="{{ $key }}" autocomplete="off" @checked(old('reason', $reason) === $key) data-reason>
                            <label class="btn btn-outline-primary" for="reason_{{ $key }}">{{ $label }}</label>
                        @endforeach
                    </div>
                    @error('reason')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                </div>
            </div>
        </section>

        {{-- 3. What the reason needs --}}
        <section class="tl-row tl-step" data-step="details">
            <span class="tl-label" data-details-title>Details</span>
            <div>
                <div class="tl-summary"><span data-summary></span><a href="#" class="tl-change" data-change>Change</a></div>
                <div class="tl-body">
                    <div data-show-reason="rating_update">
                        <div class="d-flex flex-wrap gap-2 align-items-end">
                            <div>
                                <label class="form-label small text-secondary mb-1" for="rating_from">Current rating</label>
                                <select id="rating_from" name="rating[from]" class="form-select @error('rating.to') is-invalid @enderror" style="width: 8rem">
                                    <option value=""></option>
                                    @foreach($ratings as $r)<option @selected(($oldRating['from'] ?? '') === $r)>{{ $r }}</option>@endforeach
                                </select>
                            </div>
                            <span class="text-secondary pb-2">→</span>
                            <div>
                                <label class="form-label small text-secondary mb-1" for="rating_to">Changed to</label>
                                <select id="rating_to" name="rating[to]" class="form-select @error('rating.to') is-invalid @enderror" style="width: 8rem">
                                    <option value=""></option>
                                    @foreach($ratings as $r)<option @selected(($oldRating['to'] ?? '') === $r)>{{ $r }}</option>@endforeach
                                </select>
                            </div>
                            <div class="form-check ms-2 pb-2">
                                <input type="hidden" name="rating[fast_track]" value="0">
                                <input class="form-check-input" type="checkbox" name="rating[fast_track]" value="1" id="rating_ft" @checked(($oldRating['fast_track'] ?? '') === '1')>
                                <label class="form-check-label" for="rating_ft">Fast track</label>
                            </div>
                        </div>
                        @error('rating.to')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                        <div class="mt-2" data-rating-why hidden style="max-width: 36rem">
                            <label for="rating_why" class="form-label small text-secondary mb-1">Not a usual upgrade: why did the rating change?</label>
                            <input id="rating_why" name="rating[why]" class="form-control @error('rating.why') is-invalid @enderror" value="{{ $oldRating['why'] ?? '' }}" maxlength="255" placeholder="Goes into the comment: 'This is due to ...'">
                            @error('rating.why')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    </div>

                    <div data-show-reason="transfer_in">
                        <div class="tl-checks mb-3">
                            <div class="tl-check">
                                <span>Disciplinary history in the last 12 months <span class="tl-hint">(check CERT)</span></span>
                                <div class="btn-group btn-group-sm" role="group" aria-label="Disciplinary history">
                                    <input type="radio" class="btn-check" name="check_disciplinary" id="tc_dis_none" value="none" autocomplete="off" @checked(old('reason') === 'transfer_in' && old('check_disciplinary') === 'none') data-check>
                                    <label class="btn btn-outline-success" for="tc_dis_none">None</label>
                                    <input type="radio" class="btn-check" name="check_disciplinary" id="tc_dis_found" value="found" autocomplete="off" @checked(old('reason') === 'transfer_in' && old('check_disciplinary') === 'found') data-check>
                                    <label class="btn btn-outline-danger" for="tc_dis_found">Found</label>
                                </div>
                            </div>
                            <div class="tl-check">
                                <span>Request came from the email address on their VATSIM account</span>
                                <div class="btn-group btn-group-sm" role="group" aria-label="Sender email">
                                    <input type="radio" class="btn-check" name="check_email" id="tc_mail_yes" value="yes" autocomplete="off" @checked(old('check_email') === 'yes') data-check>
                                    <label class="btn btn-outline-success" for="tc_mail_yes">Yes</label>
                                    <input type="radio" class="btn-check" name="check_email" id="tc_mail_no" value="no" autocomplete="off" @checked(old('check_email') === 'no') data-check>
                                    <label class="btn btn-outline-danger" for="tc_mail_no">No</label>
                                </div>
                            </div>
                            @if(old('reason') === 'transfer_in')@error('check_disciplinary')<div class="text-danger small">{{ $message }}</div>@enderror @endif
                            @error('check_email')<div class="text-danger small">{{ $message }}</div>@enderror
                        </div>
                        <div class="btn-group" role="group" aria-label="Transfer decision">
                            <input type="radio" class="btn-check" name="decision" id="td_approved" value="approved" autocomplete="off" @checked(old('reason') === 'transfer_in' && old('decision') === 'approved') data-decision>
                            <label class="btn btn-outline-success" for="td_approved">Accept</label>
                            <input type="radio" class="btn-check" name="decision" id="td_denied" value="denied" autocomplete="off" @checked(old('reason') === 'transfer_in' && old('decision') === 'denied') data-decision>
                            <label class="btn btn-outline-danger" for="td_denied">Deny</label>
                        </div>
                        @if(old('reason') === 'transfer_in')@error('decision')<div class="text-danger small mt-1">{{ $message }}</div>@enderror @endif

                        <p class="text-danger small mt-2 mb-0" data-blocked hidden></p>
                        <div class="tl-sub" data-show-decision="approved">
                            <div class="tl-reqs" data-reqs>
                                <span class="form-label small text-secondary d-block mb-1">Before accepting, confirm</span>
                                @foreach(VatssaTerminal::REQUIREMENTS['transfer_in'] as $key => $label)
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" name="requirements[{{ $key }}]" value="1" id="req_transfer_in_{{ $key }}" @checked(old('reason') === 'transfer_in' && (old('requirements')[$key] ?? '') === '1') data-req>
                                        <label class="form-check-label" for="req_transfer_in_{{ $key }}">{{ $label }}</label>
                                    </div>
                                @endforeach
                                @if(old('reason') === 'transfer_in')@error('requirements')<div class="text-danger small">{{ $message }}</div>@enderror @endif
                            </div>
                            <span class="form-label small text-secondary d-block mb-1 mt-3">From where</span>
                            <div class="d-flex flex-wrap gap-2">
                                <input id="previous_region" name="previous_region" aria-label="Region" class="form-control text-uppercase @error('previous_region') is-invalid @enderror" style="width: 7rem" value="{{ old('previous_region', 'EMEA') }}" maxlength="8" placeholder="Region">
                                <input id="previous_division" name="previous_division" aria-label="Division" class="form-control text-uppercase @error('previous_division') is-invalid @enderror" style="width: 7rem" value="{{ old('previous_division') }}" maxlength="10" placeholder="Division">
                                <input id="previous_subdivision" name="previous_subdivision" aria-label="vACC" class="form-control text-uppercase" style="width: 9rem" value="{{ old('previous_subdivision') }}" maxlength="10" placeholder="vACC">
                            </div>
                            @error('previous_region')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                            @error('previous_division')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                            <p class="text-warning small mt-2 mb-0" id="notEmea" hidden>Outside EMEA. A region transfer is denied and referred to myVATSIM.</p>
                            <span class="form-label small text-secondary d-block mb-1 mt-3">Changed to</span>
                            <div class="d-flex flex-wrap gap-2">
                                <input id="division_to" name="division_to" aria-label="Changed to division" class="form-control text-uppercase" style="width: 7rem" value="{{ old('division_to', $owner) }}" maxlength="10" placeholder="Division">
                                <input id="subdivision_to" name="subdivision_to" aria-label="Changed to vACC" class="form-control text-uppercase" style="width: 12rem" value="{{ old('subdivision_to') }}" maxlength="9" placeholder="vACC (optional)">
                            </div>
                        </div>

                        <div class="tl-sub" data-show-decision="denied" style="max-width: 36rem">
                            <label for="deny_reason" class="form-label small text-secondary mb-1">Why denied</label>
                            <select id="deny_reason" name="deny_reason" class="form-select @error('deny_reason') is-invalid @enderror" data-deny>
                                <option value=""></option>
                                @foreach(VatssaTerminal::DENY_REASONS as $key => $label)
                                    <option value="{{ $key }}" @selected(old('reason') === 'transfer_in' && old('deny_reason') === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                            @if(old('reason') === 'transfer_in')@error('deny_reason')<div class="invalid-feedback">{{ $message }}</div>@enderror @endif
                            <textarea name="deny_other" rows="2" class="form-control mt-2 @error('deny_other') is-invalid @enderror" maxlength="500" placeholder="The reason, as the member will read it" data-deny-other>{{ old('reason') === 'transfer_in' ? old('deny_other') : '' }}</textarea>
                        </div>

                        <div class="tl-sub" style="max-width: 36rem" data-email-row>
                            <div class="form-check">
                                <input type="hidden" name="send_email" value="0">
                                <input class="form-check-input" type="checkbox" name="send_email" value="1" id="send_email" @checked(old('send_email', '1') === '1')>
                                <label class="form-check-label" for="send_email">Email the member the outcome</label>
                            </div>
                            <div id="emailBox" class="mt-2">
                                <input id="email" name="email" type="email" aria-label="Address the request came from" class="form-control @error('email') is-invalid @enderror" value="{{ old('email') }}" maxlength="255" placeholder="Address the request came from">
                                @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                <div class="form-text">Used to send the email, then dropped.</div>
                            </div>
                        </div>
                    </div>

                    <div data-show-reason="visiting">
                        <div class="tl-checks mb-3">
                            <div class="tl-check">
                                <span>Disciplinary history in the last 12 months <span class="tl-hint">(check CERT)</span></span>
                                <div class="btn-group btn-group-sm" role="group" aria-label="Disciplinary history">
                                    <input type="radio" class="btn-check" name="check_disciplinary" id="vc_dis_none" value="none" autocomplete="off" @checked(old('reason') === 'visiting' && old('check_disciplinary') === 'none') data-check>
                                    <label class="btn btn-outline-success" for="vc_dis_none">None</label>
                                    <input type="radio" class="btn-check" name="check_disciplinary" id="vc_dis_found" value="found" autocomplete="off" @checked(old('reason') === 'visiting' && old('check_disciplinary') === 'found') data-check>
                                    <label class="btn btn-outline-danger" for="vc_dis_found">Found</label>
                                </div>
                            </div>
                            @if(old('reason') === 'visiting')@error('check_disciplinary')<div class="text-danger small">{{ $message }}</div>@enderror @endif
                        </div>
                        <div class="btn-group" role="group" aria-label="Visiting decision">
                            <input type="radio" class="btn-check" name="decision" id="vd_accepted" value="accepted" autocomplete="off" @checked(old('reason') === 'visiting' && old('decision') === 'accepted') data-decision>
                            <label class="btn btn-outline-success" for="vd_accepted">Accept</label>
                            <input type="radio" class="btn-check" name="decision" id="vd_not_accepted" value="not_accepted" autocomplete="off" @checked(old('reason') === 'visiting' && old('decision') === 'not_accepted') data-decision>
                            <label class="btn btn-outline-danger" for="vd_not_accepted">Deny</label>
                        </div>
                        @if(old('reason') === 'visiting')@error('decision')<div class="text-danger small mt-1">{{ $message }}</div>@enderror @endif
                        <p class="text-danger small mt-2 mb-0" data-blocked hidden></p>
                        <div class="tl-sub" data-show-decision="accepted">
                            <div class="tl-reqs" data-reqs>
                                <span class="form-label small text-secondary d-block mb-1">Before accepting, confirm</span>
                                @foreach(VatssaTerminal::REQUIREMENTS['visiting'] as $key => $label)
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" name="requirements[{{ $key }}]" value="1" id="req_visiting_{{ $key }}" @checked(old('reason') === 'visiting' && (old('requirements')[$key] ?? '') === '1') data-req>
                                        <label class="form-check-label" for="req_visiting_{{ $key }}">{{ $label }}</label>
                                    </div>
                                @endforeach
                                @if(old('reason') === 'visiting')@error('requirements')<div class="text-danger small">{{ $message }}</div>@enderror @endif
                            </div>
                        </div>
                        <div class="tl-sub" data-show-decision="not_accepted" style="max-width: 36rem">
                            <label for="visit_deny_reason" class="form-label small text-secondary mb-1">Why denied</label>
                            <select id="visit_deny_reason" name="deny_reason" class="form-select" data-deny>
                                <option value=""></option>
                                @foreach(VatssaTerminal::VISIT_DENY_REASONS as $key => $label)
                                    <option value="{{ $key }}" @selected(old('reason') === 'visiting' && old('deny_reason') === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                            <textarea name="deny_other" rows="2" class="form-control mt-2" maxlength="500" placeholder="The reason" data-deny-other>{{ old('reason') === 'visiting' ? old('deny_other') : '' }}</textarea>
                        </div>
                    </div>

                    <div data-show-reason="other" style="max-width: 36rem">
                        <label for="reason_other" class="form-label small text-secondary mb-1">Profile viewed to determine …</label>
                        <input id="reason_other" name="reason_other" class="form-control @error('reason_other') is-invalid @enderror" value="{{ old('reason_other') }}" maxlength="255" placeholder="e.g. a question from VATSIM Membership">
                        @error('reason_other')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>

                    <div class="text-danger small mt-2" data-details-error hidden></div>
                    <button type="button" class="btn btn-primary tl-next" data-next>Continue</button>
                </div>
            </div>
        </section>

        {{-- 4. Further actions, the comment and notes --}}
        <div class="tl-final" data-step="done">
            <section class="tl-row">
                <span class="tl-label">Further actions</span>
                <div>
                    <div class="tl-actions" data-actions>
                        @foreach(VatssaTerminal::FURTHER_ACTIONS as $type)
                            @php($spec = VatssaTerminal::ACTIONS[$type])
                            @php($row = $oldActions[$type] ?? [])
                            <div class="tl-arow" data-action="{{ $type }}" @if(($row['on'] ?? '') !== '1') hidden @endif>
                                <input type="hidden" name="actions[{{ $type }}][on]" value="{{ ($row['on'] ?? '') === '1' ? '1' : '0' }}" data-on>
                                <div class="tl-aname">
                                    {{ $spec['label'] }}
                                    @unless($spec['used'])<div class="text-secondary small fw-normal">Not normally used</div>@endunless
                                </div>
                                <div>
                                    @if($type === 'rating_change')
                                        <div class="d-flex gap-2 align-items-center flex-wrap">
                                            @foreach(['from' => 'From', 'to' => 'To'] as $field => $fieldLabel)
                                                @if(! $loop->first)<span class="text-secondary">→</span>@endif
                                                <select name="actions[rating_change][{{ $field }}]" class="form-select form-select-sm" style="width: 6.5rem" aria-label="Rating {{ strtolower($fieldLabel) }}">
                                                    <option value="">{{ $fieldLabel }}</option>
                                                    @foreach($ratings as $r)<option @selected(($row[$field] ?? '') === $r)>{{ $r }}</option>@endforeach
                                                </select>
                                            @endforeach
                                        </div>
                                    @elseif($type === 'division_change')
                                        <div class="d-flex gap-2 align-items-center flex-wrap">
                                            <span class="tl-hint" style="width: 2.5rem">From</span>
                                            <input name="actions[division_change][from]" class="form-control form-control-sm text-uppercase" style="width: 6.5rem" placeholder="Division" aria-label="From division" value="{{ $row['from'] ?? '' }}" maxlength="10">
                                            <input name="actions[division_change][from_sub]" class="form-control form-control-sm text-uppercase" style="width: 6.5rem" placeholder="vACC" aria-label="From vACC" value="{{ $row['from_sub'] ?? '' }}" maxlength="9">
                                        </div>
                                        <div class="d-flex gap-2 align-items-center flex-wrap mt-2">
                                            <span class="tl-hint" style="width: 2.5rem">To</span>
                                            <input name="actions[division_change][to]" class="form-control form-control-sm text-uppercase" style="width: 6.5rem" placeholder="Division" aria-label="To division" value="{{ $row['to'] ?? $owner }}" maxlength="10">
                                            <input name="actions[division_change][to_sub]" class="form-control form-control-sm text-uppercase" style="width: 6.5rem" placeholder="vACC" aria-label="To vACC" value="{{ $row['to_sub'] ?? '' }}" maxlength="9">
                                        </div>
                                    @endif
                                    @error("actions.$type.to")<div class="text-danger small">{{ $message }}</div>@enderror
                                    <input name="actions[{{ $type }}][note]" aria-label="Why" class="form-control form-control-sm {{ in_array($type, ['rating_change', 'division_change'], true) ? 'mt-2' : '' }} @error("actions.$type.note") is-invalid @enderror" maxlength="500"
                                           placeholder="{{ $type === 'other' ? 'What did you do, and why?' : 'Why?' }}" value="{{ $row['note'] ?? '' }}" data-action-why>
                                    @error("actions.$type.note")<div class="invalid-feedback">{{ $message }}</div>@enderror
                                    @error("actions.$type.on")<div class="text-danger small">{{ $message }}</div>@enderror
                                </div>
                                <button type="button" class="btn btn-sm btn-link text-secondary tl-remove" aria-label="Remove {{ $spec['label'] }}" title="Remove" data-remove>&times;</button>
                            </div>
                        @endforeach
                    </div>
                    <div class="dropdown">
                        <button type="button" class="btn btn-sm btn-outline-primary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="fas fa-plus"></i> Add further actions done</button>
                        <ul class="dropdown-menu">
                            @foreach(VatssaTerminal::FURTHER_ACTIONS as $type)
                                @if(VatssaTerminal::ACTIONS[$type]['used'])<li><button type="button" class="dropdown-item" data-add-type="{{ $type }}">{{ VatssaTerminal::ACTIONS[$type]['label'] }}</button></li>@endif
                            @endforeach
                            <li><hr class="dropdown-divider"></li>
                            <li><h6 class="dropdown-header">Not normally used</h6></li>
                            @foreach(VatssaTerminal::FURTHER_ACTIONS as $type)
                                @unless(VatssaTerminal::ACTIONS[$type]['used'])<li><button type="button" class="dropdown-item" data-add-type="{{ $type }}">{{ VatssaTerminal::ACTIONS[$type]['label'] }}</button></li>@endunless
                            @endforeach
                        </ul>
                    </div>
                </div>
            </section>

            <section class="tl-row">
                <label for="comment" class="tl-label">Comment</label>
                <div style="max-width: 40rem">
                    <textarea id="comment" name="comment" rows="3" class="form-control @error('comment') is-invalid @enderror" maxlength="1000" placeholder="SSA - ..." data-comment>{{ old('comment') }}</textarea>
                    @error('comment')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="d-flex align-items-center gap-3 mt-2">
                        <button type="button" class="btn btn-primary btn-sm" data-copy><i class="far fa-copy"></i> Copy comment</button>
                        <span class="tl-hint" data-comment-state></span>
                        <button type="button" class="btn btn-sm btn-link p-0" data-redraft hidden>Use the written comment</button>
                    </div>
                </div>
            </section>

            <section class="tl-row">
                <label for="notes" class="tl-label">Notes</label>
                <div style="max-width: 40rem">
                    <textarea id="notes" name="notes" rows="2" class="form-control" maxlength="5000">{{ old('notes') }}</textarea>
                    <div class="d-flex gap-2 tl-next">
                        <button class="btn btn-success">Save</button>
                        <a href="{{ route('vatssa.terminal.index') }}" class="btn btn-link">Cancel</a>
                    </div>
                </div>
            </section>
        </div>
    </div>
</div>
</form>

<script>
(function () {
    var form = document.getElementById('terminalForm');
    var draftUrl = @json(route('vatssa.terminal.comment-draft'));
    var reasonLabels = @json(VatssaTerminal::REASONS);
    var order = ['member', 'reason', 'details', 'done'];
    var steps = {};
    order.forEach(function (key) { steps[key] = form.querySelector('[data-step="' + key + '"]'); });
    var q = function (sel) { return form.querySelector(sel); };
    var region = q('#previous_region');
    var drafted = '', lastSignature = null;

    function reason() { var r = q('[data-reason]:checked'); return r ? r.value : ''; }
    function hasDetails(r) { return r !== '' && r !== 'staff_check'; }
    function decision() { var d = q('[data-show-reason="' + reason() + '"] [data-decision]:checked'); return d ? d.value : ''; }
    var trained = ['OBS', 'S1', 'S2', 'S3', 'C1'];
    function ratingOwnWording(f, t, ft) {
        var fi = trained.indexOf(f), ti = trained.indexOf(t);
        return ft || (fi > -1 && ti > fi) || (['I1', 'I3'].indexOf(t) > -1 && ['C1', 'C3', 'I1'].indexOf(f) > -1)
            || (['I1', 'I3'].indexOf(f) > -1 && ['C1', 'C3'].indexOf(t) > -1) || (f === 'C1' && t === 'C3');
    }
    function needsRatingWhy() { var f = q('#rating_from').value, t = q('#rating_to').value; return f && t && f !== t && !ratingOwnWording(f, t, q('#rating_ft').checked); }
    function check(name) { var c = q('[data-show-reason="' + reason() + '"] [name="' + name + '"]:checked'); return c ? c.value : ''; }
    function blocker() {
        if (check('check_disciplinary') === 'found') { return 'Disciplinary history found: this cannot be accepted. Deny it.'; }
        if (reason() === 'transfer_in' && check('check_email') === 'no') { return 'Not from the account\'s email address: this cannot be accepted. Deny it.'; }
        return '';
    }
    function reqsTicked() { var box = q('[data-show-reason="' + reason() + '"] [data-reqs]'); return !box || Array.prototype.every.call(box.querySelectorAll('[data-req]'), function (c) { return c.checked; }); }
    function denyBox() { return q('[data-show-reason="' + reason() + '"] [data-deny]'); }
    function notEmea() { return region.value.trim() !== '' && region.value.trim().toUpperCase() !== 'EMEA'; }
    function row(type) { return q('[data-action="' + type + '"]'); }
    function setOn(type, on) { row(type).querySelector('[data-on]').value = on ? '1' : '0'; }
    function isOn(type) { return row(type).querySelector('[data-on]').value === '1'; }

    function go(target) {
        var reached = false;
        order.forEach(function (key) {
            var el = steps[key];
            var skip = key === 'details' && !hasDetails(reason());
            el.classList.remove('is-active', 'is-done');
            if (key === target) { reached = true; el.hidden = false; el.classList.add('is-active'); return; }
            el.hidden = reached || skip;
            if (!reached) { el.classList.add('is-done'); }
        });
        refresh();
        summaries();
        if (target === 'done') { draft(); }
    }

    function summaries() {
        var when = q('#opened_at').value ? q('#opened_at').value.replace('T', ' ') + 'z' : 'now';
        steps.member.querySelector('[data-summary]').textContent = q('#cid').value.trim() + ' · opened ' + when + (q('#opened_in_error').checked ? ' · OPENED IN ERROR' : '');
        steps.reason.querySelector('[data-summary]').textContent = reasonLabels[reason()] || '';
        var r = reason(), text = '', d = decision(), deny = denyBox();
        var why = deny && deny.value ? ', ' + deny.selectedOptions[0].text.toLowerCase() : '';
        if (r === 'rating_update') { text = q('#rating_from').value + ' → ' + q('#rating_to').value + (q('#rating_ft').checked ? ', fast track' : ''); }
        if (r === 'transfer_in') { text = d === 'approved' ? 'Accepted, ' + [region.value, q('#previous_division').value].filter(Boolean).join(' / ').toUpperCase() + ' → ' + q('#division_to').value.toUpperCase() : 'Denied' + why; }
        if (r === 'visiting') { text = d === 'accepted' ? 'Accepted' : 'Denied' + why; }
        if (r === 'other') { text = q('#reason_other').value; }
        steps.details.querySelector('[data-summary]').textContent = text;
        steps.details.querySelector('[data-details-title]').textContent = { rating_update: 'Rating', transfer_in: 'Transfer', visiting: 'Visiting', other: 'Why, exactly' }[r] || 'Details';
    }

    function detailsError() {
        var r = reason(), d = decision(), deny = denyBox();
        if (r === 'rating_update' && (!q('#rating_from').value || !q('#rating_to').value || q('#rating_from').value === q('#rating_to').value)) { return 'Pick the current rating and the new one.'; }
        if (r === 'other' && !q('#reason_other').value.trim()) { return 'Say why the profile was opened.'; }
        if (r === 'rating_update' && needsRatingWhy() && !q('#rating_why').value.trim()) { return 'Say why the rating changed.'; }
        if ((r === 'transfer_in' || r === 'visiting') && !check('check_disciplinary')) { return 'Check CERT for disciplinary history first.'; }
        if (r === 'transfer_in' && !check('check_email')) { return 'Check the request came from the account\'s email address.'; }
        if ((r === 'transfer_in' || r === 'visiting') && !d) { return 'Accept or deny.'; }
        if ((d === 'approved' || d === 'accepted') && blocker()) { return blocker(); }
        if ((d === 'approved' || d === 'accepted') && !reqsTicked()) { return 'Confirm every requirement before accepting, or deny the request.'; }
        if (r === 'transfer_in' && d === 'approved') {
            if (!region.value.trim() || !q('#previous_division').value.trim()) { return 'Give the region and division they came from.'; }
            if (notEmea()) { return 'Outside EMEA: deny it as a region transfer.'; }
        }
        if (deny && !deny.closest('[hidden]') && !deny.value) { return 'Say why it was denied.'; }
        if (deny && !deny.closest('[hidden]') && deny.value === 'other' && !deny.parentNode.querySelector('[data-deny-other]').value.trim()) { return 'Write the reason.'; }
        if (r === 'transfer_in' && q('#send_email').checked && !q('#email').value.trim()) { return 'Give the address the request came from, or untick the email.'; }
        return '';
    }

    // The comment is written on the server from the form, so its wording lives in one place.
    // Rewritten only when the earlier steps changed, and never over words the operator changed.
    function draft() {
        var box = q('[data-comment]');
        var data = new FormData(form);
        var sig = JSON.stringify(Array.from(data.entries()).filter(function (e) { return !/^(comment|notes|_token)/.test(e[0]); }));
        if (sig === lastSignature) { return; }
        lastSignature = sig;
        fetch(draftUrl, { method: 'POST', body: data, headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (res) { return res.ok ? res.json() : { text: '' }; })
            .then(function (json) {
                var reworded = box.value.trim() !== '' && box.value.trim() !== drafted.trim();
                drafted = json.text || '';
                if (!reworded) { box.value = drafted; }
                refresh();
            });
    }

    function refresh() {
        var r = reason(), d = decision();
        form.querySelectorAll('[data-show-reason]').forEach(function (box) {
            var on = box.getAttribute('data-show-reason') === r;
            box.hidden = !on;
            box.querySelectorAll('input, select, textarea').forEach(function (el) { el.disabled = !on; });
        });
        form.querySelectorAll('[data-show-decision]').forEach(function (box) {
            var on = !box.closest('[data-show-reason]').hidden && box.getAttribute('data-show-decision') === d;
            box.hidden = !on;
            box.querySelectorAll('input, select, textarea').forEach(function (el) { el.disabled = !on; });
        });
        form.querySelectorAll('[data-deny]').forEach(function (sel) { sel.parentNode.querySelector('[data-deny-other]').hidden = sel.value !== 'other'; });
        q('#notEmea').hidden = !(r === 'transfer_in' && d === 'approved' && notEmea());
        q('[data-rating-why]').hidden = !needsRatingWhy();
        q('#rating_why').disabled = !needsRatingWhy() || r !== 'rating_update';
        q('[data-error-panel]').hidden = !q('#opened_in_error').checked;
        q('#opened_in_error_reason').disabled = !q('#opened_in_error').checked;
        form.querySelectorAll('[data-blocked]').forEach(function (p) {
            var show = !p.closest('[data-show-reason]').hidden && (d === 'approved' || d === 'accepted') && blocker() !== '';
            p.hidden = !show; p.textContent = show ? blocker() : '';
        });
        q('[data-email-row]').hidden = !d;
        q('#emailBox').hidden = !q('#send_email').checked;
        q('[data-when-line]').hidden = !q('[data-when-box]').hidden;

        // Further actions: a row shows while it is on. The reason's own change is not offered again.
        var taken = r === 'rating_update' ? 'rating_change' : (r === 'transfer_in' && d === 'approved' ? 'division_change' : null);
        if (taken && isOn(taken)) { setOn(taken, false); }
        var first = true;
        form.querySelectorAll('[data-action]').forEach(function (box) {
            var type = box.getAttribute('data-action'), on = isOn(type);
            box.hidden = !on;
            box.classList.toggle('is-first', on && first);
            if (on) { first = false; }
            box.querySelectorAll('input:not([data-on]), select').forEach(function (el) { el.disabled = !on; });
            var item = q('[data-add-type="' + type + '"]');
            if (item) { item.closest('li').hidden = on || type === taken; }
        });

        var text = q('[data-comment]').value.trim();
        q('[data-comment-state]').textContent = text === '' ? '' : (text === drafted.trim() ? 'Written from what you entered' : 'Your wording');
        q('[data-redraft]').hidden = drafted === '' || text === drafted.trim();
        q('[data-copy]').disabled = text === '';
    }

    form.addEventListener('click', function (e) {
        var next = e.target.closest('[data-next]');
        if (next) {
            var step = next.closest('[data-step]').getAttribute('data-step');
            if (step === 'member') {
                var ok = /^\d{6,8}$/.test(q('#cid').value.trim());
                q('#cid').classList.toggle('is-invalid', !ok);
                var why = q('#opened_in_error_reason');
                var errOk = !q('#opened_in_error').checked || why.value.trim() !== '';
                why.classList.toggle('is-invalid', !errOk);
                if (!errOk) { why.focus(); }
                if (ok && errOk) { go(reason() ? (hasDetails(reason()) ? 'details' : 'done') : 'reason'); }
            }
            if (step === 'details') {
                var err = detailsError(), box = q('[data-details-error]');
                box.textContent = err;
                box.hidden = !err;
                if (!err) { go('done'); }
            }
        }
        var change = e.target.closest('[data-change]');
        if (change) { e.preventDefault(); go(change.closest('[data-step]').getAttribute('data-step')); }
        if (e.target.closest('[data-when-change]')) { e.preventDefault(); q('[data-when-box]').hidden = false; q('#opened_at').focus(); refresh(); }
        if (e.target.closest('[data-redraft]')) { q('[data-comment]').value = drafted; refresh(); }
        var remove = e.target.closest('[data-remove]');
        if (remove) { setOn(remove.closest('[data-action]').getAttribute('data-action'), false); refresh(); draft(); }
        var add = e.target.closest('[data-add-type]');
        if (add) {
            var type = add.getAttribute('data-add-type');
            setOn(type, true);
            refresh();
            draft();
            var focus = row(type).querySelector('select, input:not([type=hidden])');
            if (focus) { focus.focus(); }
        }
    });

    form.addEventListener('change', function (e) {
        if (e.target.matches('[data-reason]')) { go(hasDetails(reason()) ? 'details' : 'done'); return; }
        if (e.target === q('#opened_in_error') && steps.done.classList.contains('is-active')) { lastSignature = null; draft(); }
        refresh();
        if (e.target.closest('[data-action]')) { draft(); }
    });
    // Typing in a further action rewrites the comment a moment after the last key.
    var timer = null;
    form.addEventListener('input', function (e) {
        if (e.target === region || e.target.matches('[data-comment]')) { refresh(); }
        if (e.target.closest('[data-action]') || (e.target.id === 'opened_in_error_reason' && steps.done.classList.contains('is-active'))) { clearTimeout(timer); timer = setTimeout(draft, 400); }
    });
    q('#cid').addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); steps.member.querySelector('[data-next]').click(); } });

    q('[data-copy]').addEventListener('click', function (e) {
        var text = q('[data-comment]').value.trim(), button = e.currentTarget;
        if (!text || !navigator.clipboard) { return; }
        navigator.clipboard.writeText(text).then(function () {
            button.innerHTML = '<i class="fas fa-check"></i> Copied';
            setTimeout(function () { button.innerHTML = '<i class="far fa-copy"></i> Copy comment'; }, 1500);
        });
    });

    // After a failed save, open every step so each error is in view.
    if (form.getAttribute('data-has-errors') === '1') {
        drafted = q('[data-comment]').value;
        order.forEach(function (key) { steps[key].hidden = key === 'details' && !hasDetails(reason()); steps[key].classList.add('is-active'); });
        refresh();
    } else {
        go('member');
    }
})();
</script>
@endsection
