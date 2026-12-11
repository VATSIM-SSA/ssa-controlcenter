@extends('layouts.app')

@section('title', 'Log a profile opened')

@use('App\Services\VatssaTerminal')
@php
    $oldReason = old('reason', $reason);
    $oldActions = old('actions', ['comment' => ['on' => '1']]);
    $usedActions = array_filter(VatssaTerminal::ACTIONS, fn ($spec) => $spec['used']);
    $rareActions = array_filter(VatssaTerminal::ACTIONS, fn ($spec) => ! $spec['used']);
    $rareOpen = collect($rareActions)->keys()->contains(fn ($type) => ($oldActions[$type]['on'] ?? '') === '1');
@endphp

@section('header')
@include('vatssa.terminal._style')
@endsection

@section('content')
<form method="post" action="{{ route('vatssa.terminal.store') }}" id="terminalForm" class="tl-form" novalidate>@csrf
<div class="card shadow mb-4">
    <div class="card-body py-1 px-4">
        @if($errors->any())
            <div class="alert alert-danger mt-3 mb-1">Check the fields marked below.</div>
        @endif

        <div class="tl-row">
            <label for="cid" class="tl-label">VATSIM ID</label>
            <div class="d-flex flex-wrap gap-3 align-items-start">
                <div style="width: 11rem">
                    <input id="cid" name="cid" inputmode="numeric" class="form-control @error('cid') is-invalid @enderror" value="{{ old('cid', $cid) }}" required autofocus>
                    @error('cid')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                @if($memberName)<span class="pt-2 text-secondary">{{ $memberName }}</span>@endif
            </div>
        </div>

        <div class="tl-row">
            <label for="opened_at" class="tl-label">Opened (UTC)</label>
            <div class="d-flex flex-wrap gap-4 align-items-center">
                <div>
                    <input id="opened_at" name="opened_at" type="datetime-local" class="form-control @error('opened_at') is-invalid @enderror" style="width: 15rem"
                           value="{{ old('opened_at', now()->format('Y-m-d\TH:i')) }}" max="{{ now()->addMinute()->format('Y-m-d\TH:i') }}" required>
                    @error('opened_at')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="form-check mb-0">
                    <input type="hidden" name="opened_in_error" value="0">
                    <input class="form-check-input" type="checkbox" name="opened_in_error" value="1" id="opened_in_error" @checked(old('opened_in_error') === '1')>
                    <label class="form-check-label" for="opened_in_error">Opened in error</label>
                </div>
            </div>
        </div>

        <div class="tl-row">
            <span class="tl-label">Reason</span>
            <div>
                <div class="btn-group flex-wrap" role="group" aria-label="Reason">
                    @foreach(VatssaTerminal::REASONS as $key => $label)
                        <input type="radio" class="btn-check" name="reason" id="reason_{{ $key }}" value="{{ $key }}" autocomplete="off" @checked($oldReason === $key) data-reason>
                        <label class="btn btn-outline-primary" for="reason_{{ $key }}">{{ $label }}</label>
                    @endforeach
                </div>
                @error('reason')<div class="text-danger small mt-1">{{ $message }}</div>@enderror

                <div class="tl-sub" data-show-reason="other" style="max-width: 36rem">
                    <label for="reason_other" class="form-label">Why was it opened?</label>
                    <input id="reason_other" name="reason_other" class="form-control @error('reason_other') is-invalid @enderror" value="{{ old('reason_other') }}" maxlength="255">
                    @error('reason_other')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>

                {{-- Transfer in --}}
                <div data-show-reason="transfer_in">
                    <div class="tl-sub">
                        <span class="form-label d-block">Coming from</span>
                        <div class="d-flex flex-wrap gap-2">
                            <input id="previous_region" name="previous_region" aria-label="Previous region" class="form-control text-uppercase @error('previous_region') is-invalid @enderror" style="width: 7rem" value="{{ old('previous_region', 'EMEA') }}" maxlength="8" placeholder="Region">
                            <input id="previous_division" name="previous_division" aria-label="Previous division" class="form-control text-uppercase @error('previous_division') is-invalid @enderror" style="width: 7rem" value="{{ old('previous_division') }}" maxlength="10" placeholder="Division">
                            <input id="previous_subdivision" name="previous_subdivision" aria-label="Previous subdivision" class="form-control text-uppercase" style="width: 9rem" value="{{ old('previous_subdivision') }}" maxlength="10" placeholder="Subdivision">
                        </div>
                        @error('previous_division')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                        @error('previous_region')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                    </div>
                    <p class="text-warning mt-2 mb-0" id="notEmea" hidden>Not from EMEA. This is denied, referred to myVATSIM, and marked opened in error.</p>

                    <div class="tl-sub" id="transferDecision">
                        <span class="form-label d-block">Decision</span>
                        <div class="btn-group" role="group" aria-label="Decision">
                            <input type="radio" class="btn-check" name="decision" id="td_approved" value="approved" autocomplete="off" @checked(old('reason') === 'transfer_in' && old('decision') === 'approved') data-decision>
                            <label class="btn btn-outline-success" for="td_approved">Approve</label>
                            <input type="radio" class="btn-check" name="decision" id="td_denied" value="denied" autocomplete="off" @checked(old('reason') === 'transfer_in' && old('decision') === 'denied') data-decision>
                            <label class="btn btn-outline-danger" for="td_denied">Deny</label>
                        </div>
                        <div class="form-text">Approve means the email matches, the disciplinary history is acceptable, and you have done the transfer.</div>
                        @if(old('reason') === 'transfer_in')@error('decision')<div class="text-danger small">{{ $message }}</div>@enderror @endif

                        <div class="tl-sub" id="denyBox" style="max-width: 36rem">
                            <label for="deny_reason" class="form-label">Why denied?</label>
                            <select id="deny_reason" name="deny_reason" class="form-select @error('deny_reason') is-invalid @enderror">
                                <option value="">Choose</option>
                                @foreach(VatssaTerminal::DENY_REASONS as $key => $label)
                                    <option value="{{ $key }}" @selected(old('deny_reason') === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                            @error('deny_reason')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            <textarea id="deny_other" name="deny_other" rows="2" class="form-control mt-2 @error('deny_other') is-invalid @enderror" maxlength="500" placeholder="The reason, as the member will read it in the email">{{ old('deny_other') }}</textarea>
                            @error('deny_other')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    </div>

                    <div class="tl-sub" style="max-width: 36rem">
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

                {{-- Visiting check --}}
                <div class="tl-sub" data-show-reason="visiting">
                    <span class="form-label d-block">Visiting request</span>
                    <div class="btn-group" role="group" aria-label="Visiting request">
                        <input type="radio" class="btn-check" name="decision" id="vd_accepted" value="accepted" autocomplete="off" @checked(old('reason') === 'visiting' && old('decision') === 'accepted') data-decision>
                        <label class="btn btn-outline-success" for="vd_accepted">Accepted</label>
                        <input type="radio" class="btn-check" name="decision" id="vd_not_accepted" value="not_accepted" autocomplete="off" @checked(old('reason') === 'visiting' && old('decision') === 'not_accepted') data-decision>
                        <label class="btn btn-outline-danger" for="vd_not_accepted">Not accepted</label>
                    </div>
                    <div class="form-text">Not accepted means disciplinary history rules it out.</div>
                    @if(old('reason') === 'visiting')@error('decision')<div class="text-danger small">{{ $message }}</div>@enderror @endif
                </div>
            </div>
        </div>

        <div class="tl-row">
            <span class="tl-label">Done in the terminal</span>
            <div>
                @foreach([$usedActions, $rareActions] as $group)
                    @if($loop->last)<details class="tl-rare" @if($rareOpen) open @endif><summary>More actions</summary><div class="mt-2">@endif
                    @foreach($group as $type => $spec)
                        @php($row = $oldActions[$type] ?? [])
                        <div class="tl-action" data-action>
                            <div class="form-check mb-0">
                                <input class="form-check-input" type="checkbox" name="actions[{{ $type }}][on]" value="1" id="a_{{ $type }}" @checked(($row['on'] ?? '') === '1') data-action-toggle>
                                <label class="form-check-label" for="a_{{ $type }}">{{ $spec['label'] }}</label>
                            </div>
                            <div class="tl-action-fields" data-action-fields>
                                @if(in_array('comment_code', $spec['fields'], true))
                                    <select name="actions[{{ $type }}][comment_code]" aria-label="Preset comment" class="form-select form-select-sm @error("actions.$type.comment_code") is-invalid @enderror" data-comment-select>
                                        <option value="">Which preset comment?</option>
                                        @foreach($comments as $comment)
                                            <option value="{{ $comment->code }}" data-text="{{ $comment->text }}" @selected(($row['comment_code'] ?? '') === $comment->code)>{{ $comment->code }} · {{ $comment->label }}</option>
                                        @endforeach
                                    </select>
                                    @error("actions.$type.comment_code")<div class="invalid-feedback">{{ $message }}</div>@enderror
                                    <div data-comment-copy hidden>
                                        <div class="d-flex gap-2 align-items-start mt-2">
                                            <span class="tl-comment-text flex-grow-1" data-comment-text></span>
                                            <button type="button" class="btn btn-sm btn-outline-secondary" data-copy>Copy</button>
                                        </div>
                                    </div>
                                @endif
                                @if(in_array('from', $spec['fields'], true))
                                    <div class="d-flex gap-2 align-items-center">
                                        @foreach(['from' => 'From', 'to' => 'To'] as $field => $fieldLabel)
                                            @if(! $loop->first)<span class="text-secondary">→</span>@endif
                                            @if($type === 'rating_change')
                                                <select name="actions[{{ $type }}][{{ $field }}]" class="form-select form-select-sm @error("actions.$type.to") is-invalid @enderror" style="width: 7rem" aria-label="{{ $fieldLabel }}">
                                                    <option value="">{{ $fieldLabel }}</option>
                                                    @foreach($ratings as $rating)
                                                        <option @selected(($row[$field] ?? '') === $rating)>{{ $rating }}</option>
                                                    @endforeach
                                                </select>
                                            @else
                                                <input name="actions[{{ $type }}][{{ $field }}]" class="form-control form-control-sm text-uppercase @error("actions.$type.to") is-invalid @enderror" style="width: 7rem" placeholder="{{ $fieldLabel }}"
                                                       value="{{ $row[$field] ?? ($type === 'division_change' && $field === 'to' ? $owner : '') }}" maxlength="20" aria-label="{{ $fieldLabel }}" @if($type === 'division_change' && $field === 'from') data-division-from @endif>
                                            @endif
                                        @endforeach
                                        @if(in_array('fast_track', $spec['fields'], true))
                                            <div class="form-check mb-0 ms-2">
                                                <input class="form-check-input" type="checkbox" name="actions[{{ $type }}][fast_track]" value="1" id="a_ft" @checked(($row['fast_track'] ?? '') === '1')>
                                                <label class="form-check-label" for="a_ft">Fast track</label>
                                            </div>
                                        @endif
                                    </div>
                                    @error("actions.$type.to")<div class="text-danger small">{{ $message }}</div>@enderror
                                @endif
                                @if(in_array('fast_track', $spec['fields'], true))
                                    <input name="actions[{{ $type }}][requested_by]" inputmode="numeric" aria-label="Requested by" class="form-control form-control-sm mt-2 @error("actions.$type.requested_by") is-invalid @enderror" style="width: 15rem" placeholder="Requested by (VATSIM ID)" value="{{ $row['requested_by'] ?? '' }}">
                                    @error("actions.$type.requested_by")<div class="invalid-feedback">{{ $message }}</div>@enderror
                                @endif
                                @php($noteRequired = ! $spec['used'] || $type === 'other')
                                @if($noteRequired || $type === 'referred_membership')
                                    <input name="actions[{{ $type }}][note]" aria-label="Note" class="form-control form-control-sm {{ count($spec['fields']) ? 'mt-2' : '' }} @error("actions.$type.note") is-invalid @enderror" maxlength="500"
                                           placeholder="{{ $noteRequired ? ($type === 'other' ? 'What did you do?' : 'Why? (required)') : 'Note (optional)' }}" value="{{ $row['note'] ?? '' }}">
                                    @error("actions.$type.note")<div class="invalid-feedback">{{ $message }}</div>@enderror
                                @endif
                            </div>
                        </div>
                    @endforeach
                    @if($loop->last)</div></details>@endif
                @endforeach
                <div class="form-text mt-2">Leave everything unticked if you only looked.</div>
            </div>
        </div>

        <div class="tl-row">
            <label for="notes" class="tl-label">Notes</label>
            <textarea id="notes" name="notes" rows="2" class="form-control" maxlength="5000" style="max-width: 36rem">{{ old('notes') }}</textarea>
        </div>
    </div>
    <div class="card-footer d-flex justify-content-end gap-2 py-3 px-4">
        <a href="{{ route('vatssa.terminal.index') }}" class="btn btn-link">Cancel</a>
        <button class="btn btn-success">Save</button>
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

        var decision = form.querySelector('#transferDecision [data-decision]:checked');
        document.getElementById('denyBox').hidden = !(decision && decision.value === 'denied');
        document.getElementById('deny_other').hidden = document.getElementById('deny_reason').value !== 'other';
        document.getElementById('emailBox').hidden = !document.getElementById('send_email').checked;

        form.querySelectorAll('[data-action]').forEach(function (box) {
            box.querySelector('[data-action-fields]').hidden = !box.querySelector('[data-action-toggle]').checked;
        });
        var divFrom = form.querySelector('[data-division-from]');
        if (divFrom && divFrom.value === '' && division.value) { divFrom.value = division.value.toUpperCase(); }

        var select = form.querySelector('[data-comment-select]');
        var option = select.options[select.selectedIndex];
        var text = option ? option.getAttribute('data-text') : null;
        form.querySelector('[data-comment-copy]').hidden = !text;
        form.querySelector('[data-comment-text]').textContent = text || '';
    }

    form.addEventListener('change', refresh);
    region.addEventListener('input', refresh);
    form.querySelector('[data-copy]').addEventListener('click', function (e) {
        var text = form.querySelector('[data-comment-text]').textContent;
        if (navigator.clipboard) {
            navigator.clipboard.writeText(text).then(function () { e.target.textContent = 'Copied'; setTimeout(function () { e.target.textContent = 'Copy'; }, 1500); });
        }
    });
    refresh();
})();
</script>
@endsection
