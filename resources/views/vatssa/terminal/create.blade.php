@extends('layouts.app')

@section('title', 'Log a profile opened')

@use('App\Services\VatssaTerminal')
@php
    $oldReason = old('reason', $reason);
    $oldActions = old('actions', ['comment' => ['on' => '1']]);
@endphp

@section('content')
<form method="post" action="{{ route('vatssa.terminal.store') }}" id="terminalForm" novalidate>@csrf
<div class="row">
    <div class="col-xl-7 col-lg-12">
        <div class="card shadow mb-4">
            <div class="card-header bg-primary py-3"><h6 class="m-0 fw-bold text-white">Profile opened</h6></div>
            <div class="card-body">
                @if($errors->any())
                    <div class="alert alert-danger">Check the fields marked below.</div>
                @endif
                <div class="row g-3 mb-3">
                    <div class="col-sm-4">
                        <label for="cid" class="form-label fw-bold">VATSIM ID</label>
                        <input id="cid" name="cid" inputmode="numeric" class="form-control @error('cid') is-invalid @enderror" value="{{ old('cid', $cid) }}" required autofocus>
                        @error('cid')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-sm-8">
                        <label for="member_name" class="form-label fw-bold">Name</label>
                        <input id="member_name" name="member_name" class="form-control" value="{{ old('member_name', $memberName) }}" maxlength="120" placeholder="As shown in the terminal">
                    </div>
                </div>

                <div class="mb-3">
                    <span class="form-label fw-bold d-block">Reason</span>
                    @foreach(VatssaTerminal::REASONS as $key => $label)
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="radio" name="reason" id="reason_{{ $key }}" value="{{ $key }}" @checked($oldReason === $key) data-reason>
                            <label class="form-check-label" for="reason_{{ $key }}">{{ $label }}</label>
                        </div>
                    @endforeach
                    @error('reason')<div class="text-danger small">{{ $message }}</div>@enderror
                </div>

                <div class="mb-3" data-show-reason="other">
                    <label for="reason_other" class="form-label fw-bold">Why was it opened?</label>
                    <input id="reason_other" name="reason_other" class="form-control @error('reason_other') is-invalid @enderror" value="{{ old('reason_other') }}" maxlength="255">
                    @error('reason_other')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>

                {{-- Transfer in --}}
                <div data-show-reason="transfer_in" class="border rounded p-3 mb-3 bg-light">
                    <div class="row g-3 mb-2">
                        <div class="col-sm-4">
                            <label for="previous_region" class="form-label fw-bold">Previous region</label>
                            <input id="previous_region" name="previous_region" class="form-control text-uppercase @error('previous_region') is-invalid @enderror" value="{{ old('previous_region', 'EMEA') }}" maxlength="8">
                            @error('previous_region')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-sm-4">
                            <label for="previous_division" class="form-label fw-bold">Previous division</label>
                            <input id="previous_division" name="previous_division" class="form-control text-uppercase @error('previous_division') is-invalid @enderror" value="{{ old('previous_division') }}" maxlength="10" placeholder="EUD">
                            @error('previous_division')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-sm-4">
                            <label for="previous_subdivision" class="form-label fw-bold">Previous subdivision</label>
                            <input id="previous_subdivision" name="previous_subdivision" class="form-control text-uppercase" value="{{ old('previous_subdivision') }}" maxlength="10" placeholder="Optional">
                        </div>
                    </div>
                    <div class="alert alert-warning py-2 mb-2" id="notEmea" hidden>
                        Not from EMEA: this is denied and referred to myVATSIM, and the open is marked as opened in error.
                    </div>
                    <div id="transferDecision">
                        <span class="form-label fw-bold d-block">Decision</span>
                        @foreach(VatssaTerminal::DECISIONS['transfer_in'] as $key => $label)
                            <div class="form-check form-check-inline">
                                <input class="form-check-input" type="radio" name="decision" id="td_{{ $key }}" value="{{ $key }}" @checked(old('reason') === 'transfer_in' && old('decision') === $key) data-decision>
                                <label class="form-check-label" for="td_{{ $key }}">{{ $label }}</label>
                            </div>
                        @endforeach
                        <div class="form-text">Approve means the email matches and the disciplinary history is acceptable, and you have done the transfer.</div>
                        @if(old('reason') === 'transfer_in')@error('decision')<div class="text-danger small">{{ $message }}</div>@enderror @endif
                        <div class="mt-2" id="denyBox">
                            <label for="deny_reason" class="form-label fw-bold">Why denied?</label>
                            <select id="deny_reason" name="deny_reason" class="form-select @error('deny_reason') is-invalid @enderror">
                                <option value="">Choose</option>
                                @foreach(VatssaTerminal::DENY_REASONS as $key => $label)
                                    <option value="{{ $key }}" @selected(old('deny_reason') === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                            @error('deny_reason')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            <div class="mt-2" id="denyOther">
                                <label for="deny_other" class="form-label fw-bold">Reason, for the email</label>
                                <textarea id="deny_other" name="deny_other" rows="2" class="form-control @error('deny_other') is-invalid @enderror" maxlength="500">{{ old('deny_other') }}</textarea>
                                @error('deny_other')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                        </div>
                    </div>
                    <hr>
                    <div class="form-check">
                        <input type="hidden" name="send_email" value="0">
                        <input class="form-check-input" type="checkbox" name="send_email" value="1" id="send_email" @checked(old('send_email', '1') === '1')>
                        <label class="form-check-label fw-bold" for="send_email">Send the outcome email</label>
                    </div>
                    <div class="mt-2" id="emailBox">
                        <label for="email" class="form-label">Address the request came from</label>
                        <input id="email" name="email" type="email" class="form-control @error('email') is-invalid @enderror" value="{{ old('email') }}" maxlength="255">
                        <div class="form-text">Used to send the email, then dropped. CC does not store it.</div>
                        @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                </div>

                {{-- Visiting check --}}
                <div data-show-reason="visiting" class="border rounded p-3 mb-3 bg-light">
                    <span class="form-label fw-bold d-block">Visiting request</span>
                    @foreach(VatssaTerminal::DECISIONS['visiting'] as $key => $label)
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="radio" name="decision" id="vd_{{ $key }}" value="{{ $key }}" @checked(old('reason') === 'visiting' && old('decision') === $key) data-decision>
                            <label class="form-check-label" for="vd_{{ $key }}">{{ $label }}</label>
                        </div>
                    @endforeach
                    <div class="form-text">Not accepted means disciplinary history rules it out.</div>
                    @if(old('reason') === 'visiting')@error('decision')<div class="text-danger small">{{ $message }}</div>@enderror @endif
                </div>

                <div class="row g-3">
                    <div class="col-sm-6">
                        <label for="opened_at" class="form-label fw-bold">Opened at</label>
                        <input id="opened_at" name="opened_at" type="datetime-local" class="form-control @error('opened_at') is-invalid @enderror" value="{{ old('opened_at') }}" max="{{ now()->format('Y-m-d\TH:i') }}">
                        <div class="form-text">Leave empty for now.</div>
                        @error('opened_at')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-sm-6 d-flex align-items-center">
                        <div class="form-check mt-3">
                            <input type="hidden" name="opened_in_error" value="0">
                            <input class="form-check-input" type="checkbox" name="opened_in_error" value="1" id="opened_in_error" @checked(old('opened_in_error') === '1')>
                            <label class="form-check-label" for="opened_in_error">Opened in error</label>
                        </div>
                    </div>
                </div>
                <div class="mt-3">
                    <label for="notes" class="form-label fw-bold">Notes</label>
                    <textarea id="notes" name="notes" rows="2" class="form-control" maxlength="5000">{{ old('notes') }}</textarea>
                </div>
            </div>
        </div>
    </div>

    <div class="col-xl-5 col-lg-12">
        <div class="card shadow mb-4">
            <div class="card-header bg-primary py-3"><h6 class="m-0 fw-bold text-white">What you did in the terminal</h6></div>
            <div class="card-body">
                <p class="small text-muted">Tick everything you did while the profile was open. Leave all unticked if you only looked.</p>
                @foreach(VatssaTerminal::ACTIONS as $type => $spec)
                    @php($row = $oldActions[$type] ?? [])
                    @if(! $spec['used'] && ! ($notUsedShown ?? false))
                        @php($notUsedShown = true)
                        <div class="small text-muted text-uppercase fw-bold mt-3 mb-1">Not normally used</div>
                    @endif
                    <div class="border rounded p-2 mb-2 {{ $spec['used'] ? '' : 'bg-light opacity-75' }}" data-action>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="actions[{{ $type }}][on]" value="1" id="a_{{ $type }}" @checked(($row['on'] ?? '') === '1') data-action-toggle>
                            <label class="form-check-label {{ $spec['used'] ? 'fw-bold' : '' }}" for="a_{{ $type }}">{{ $spec['label'] }}</label>
                        </div>
                        <div class="ms-4 mt-2" data-action-fields>
                            @if(in_array('comment_code', $spec['fields'], true))
                                <select name="actions[{{ $type }}][comment_code]" class="form-select form-select-sm @error("actions.$type.comment_code") is-invalid @enderror" data-comment-select>
                                    <option value="">Which preset comment?</option>
                                    @foreach($comments as $comment)
                                        <option value="{{ $comment->code }}" data-text="{{ $comment->text }}" @selected(($row['comment_code'] ?? '') === $comment->code)>{{ $comment->code }} · {{ $comment->label }}</option>
                                    @endforeach
                                </select>
                                @error("actions.$type.comment_code")<div class="invalid-feedback">{{ $message }}</div>@enderror
                                <div class="input-group input-group-sm mt-1" data-comment-copy hidden>
                                    <input class="form-control" readonly data-comment-text>
                                    <button type="button" class="btn btn-outline-secondary" data-copy>Copy</button>
                                </div>
                            @endif
                            @if(in_array('from', $spec['fields'], true))
                                <div class="row g-2">
                                    @foreach(['from' => 'From', 'to' => 'To'] as $field => $fieldLabel)
                                        <div class="col-6">
                                            @if($type === 'rating_change')
                                                <select name="actions[{{ $type }}][{{ $field }}]" class="form-select form-select-sm @error("actions.$type.to") is-invalid @enderror" aria-label="{{ $fieldLabel }}">
                                                    <option value="">{{ $fieldLabel }}</option>
                                                    @foreach($ratings as $rating)
                                                        <option @selected(($row[$field] ?? '') === $rating)>{{ $rating }}</option>
                                                    @endforeach
                                                </select>
                                            @else
                                                <input name="actions[{{ $type }}][{{ $field }}]" class="form-control form-control-sm text-uppercase @error("actions.$type.to") is-invalid @enderror" placeholder="{{ $fieldLabel }}"
                                                       value="{{ $row[$field] ?? ($type === 'division_change' && $field === 'to' ? $owner : '') }}" maxlength="20" aria-label="{{ $fieldLabel }}" @if($type === 'division_change' && $field === 'from') data-division-from @endif>
                                            @endif
                                        </div>
                                    @endforeach
                                </div>
                                @error("actions.$type.to")<div class="text-danger small">{{ $message }}</div>@enderror
                            @endif
                            @if(in_array('fast_track', $spec['fields'], true))
                                <div class="row g-2 mt-1 align-items-center">
                                    <div class="col-6">
                                        <input name="actions[{{ $type }}][requested_by]" inputmode="numeric" class="form-control form-control-sm @error("actions.$type.requested_by") is-invalid @enderror" placeholder="Requested by (VATSIM ID)" value="{{ $row['requested_by'] ?? '' }}">
                                    </div>
                                    <div class="col-6">
                                        <div class="form-check">
                                            <input class="form-check-input" type="checkbox" name="actions[{{ $type }}][fast_track]" value="1" id="a_ft" @checked(($row['fast_track'] ?? '') === '1')>
                                            <label class="form-check-label" for="a_ft">Fast track</label>
                                        </div>
                                    </div>
                                </div>
                                @error("actions.$type.requested_by")<div class="text-danger small">{{ $message }}</div>@enderror
                            @endif
                            <input name="actions[{{ $type }}][note]" class="form-control form-control-sm mt-1 @error("actions.$type.note") is-invalid @enderror" maxlength="500"
                                   placeholder="{{ $spec['used'] && $type !== 'other' ? 'Note (optional)' : 'Note (required)' }}" value="{{ $row['note'] ?? '' }}">
                            @error("actions.$type.note")<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
        <button class="btn btn-success btn-lg w-100 mb-4">Save to the Terminal log</button>
    </div>
</div>
</form>

<script>
(function () {
    var form = document.getElementById('terminalForm');
    var region = document.getElementById('previous_region');
    var division = document.getElementById('previous_division');

    function currentReason() {
        var checked = form.querySelector('[data-reason]:checked');
        return checked ? checked.value : '';
    }

    function refresh() {
        var reason = currentReason();
        form.querySelectorAll('[data-show-reason]').forEach(function (box) {
            var on = box.getAttribute('data-show-reason') === reason;
            box.hidden = !on;
            box.querySelectorAll('input, select, textarea').forEach(function (el) { el.disabled = !on; });
        });

        var notEmea = reason === 'transfer_in' && region.value.trim() !== '' && region.value.trim().toUpperCase() !== 'EMEA';
        document.getElementById('notEmea').hidden = !notEmea;
        document.getElementById('transferDecision').hidden = notEmea;

        var decision = form.querySelector('[data-show-reason="transfer_in"] [data-decision]:checked');
        var denied = notEmea || (decision && decision.value === 'denied');
        document.getElementById('denyBox').hidden = !denied || notEmea;
        document.getElementById('denyOther').hidden = document.getElementById('deny_reason').value !== 'other';
        document.getElementById('emailBox').hidden = !document.getElementById('send_email').checked;

        form.querySelectorAll('[data-action]').forEach(function (box) {
            box.querySelector('[data-action-fields]').hidden = !box.querySelector('[data-action-toggle]').checked;
        });
        var divFrom = form.querySelector('[data-division-from]');
        if (divFrom && divFrom.value === '' && division.value) { divFrom.value = division.value.toUpperCase(); }

        var select = form.querySelector('[data-comment-select]');
        if (select) {
            var option = select.options[select.selectedIndex];
            var text = option ? option.getAttribute('data-text') : null;
            form.querySelector('[data-comment-copy]').hidden = !text;
            form.querySelector('[data-comment-text]').value = text || '';
        }
    }

    form.addEventListener('change', refresh);
    form.addEventListener('input', function (e) { if (e.target === region) { refresh(); } });
    form.querySelector('[data-copy]').addEventListener('click', function () {
        var field = form.querySelector('[data-comment-text]');
        field.select();
        if (navigator.clipboard) { navigator.clipboard.writeText(field.value); }
    });
    refresh();
})();
</script>
@endsection
