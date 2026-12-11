@extends('layouts.app')

@section('title', 'Log a profile opened')

@use('App\Services\VatssaTerminal')
@php
    $oldActions = old('actions', []);
    $otherActions = array_diff_key(VatssaTerminal::ACTIONS, ['comment' => true]);
    $commentRow = $oldActions['comment'] ?? [];
@endphp

@section('header')
@include('vatssa.terminal._style')
<style>
    .tl-step[hidden] { display: none !important; }
    .tl-step .tl-summary { padding-top: .35rem; }
    .tl-step.is-active .tl-summary, .tl-step.is-done .tl-body { display: none; }
    .tl-step.is-done .tl-label { color: var(--bs-secondary-color); font-weight: 500; }
    .tl-change { font-size: .875rem; margin-left: .75rem; }
    .tl-next { margin-top: 1.1rem; }
    .tl-also { margin: .9rem 0 0; padding: 0; list-style: none; }
    .tl-also li + li { margin-top: .2rem; }
</style>
@endsection

@section('content')
<form method="post" action="{{ route('vatssa.terminal.store') }}" id="terminalForm" class="tl-form" novalidate data-has-errors="{{ $errors->any() ? '1' : '0' }}">@csrf
<div class="card shadow mb-4">
    <div class="card-body py-1 px-4">
        @if($errors->any())
            <div class="alert alert-danger mt-3 mb-1">Check the fields marked below.</div>
        @endif

        {{-- Step 1: who and when --}}
        <section class="tl-row tl-step" data-step="member">
            <span class="tl-label">Profile</span>
            <div>
                <div class="tl-summary"><span data-summary></span><a href="#" class="tl-change" data-change>Change</a></div>
                <div class="tl-body">
                    <div class="d-flex flex-wrap gap-3 align-items-start">
                        <div>
                            <label for="cid" class="form-label small text-secondary mb-1">VATSIM ID</label>
                            <input id="cid" name="cid" inputmode="numeric" class="form-control @error('cid') is-invalid @enderror" style="width: 11rem" value="{{ old('cid', $cid) }}" required autofocus>
                            @error('cid')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            <div class="invalid-feedback">Six to eight digits.</div>
                        </div>
                        <div>
                            <label for="opened_at" class="form-label small text-secondary mb-1">Opened (UTC)</label>
                            <input id="opened_at" name="opened_at" type="datetime-local" class="form-control @error('opened_at') is-invalid @enderror" style="width: 15rem"
                                   value="{{ old('opened_at', now()->format('Y-m-d\TH:i')) }}" max="{{ now()->addMinute()->format('Y-m-d\TH:i') }}" required>
                            @error('opened_at')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="form-check" style="margin-top: 2.1rem">
                            <input type="hidden" name="opened_in_error" value="0">
                            <input class="form-check-input" type="checkbox" name="opened_in_error" value="1" id="opened_in_error" @checked(old('opened_in_error') === '1')>
                            <label class="form-check-label" for="opened_in_error">Opened in error</label>
                        </div>
                    </div>
                    @if($memberName)<p class="text-secondary small mt-2">{{ $memberName }}</p>@endif
                    <button type="button" class="btn btn-primary tl-next" data-next>Continue</button>
                </div>
            </div>
        </section>

        {{-- Step 2: why --}}
        <section class="tl-row tl-step" data-step="reason">
            <span class="tl-label">Reason</span>
            <div>
                <div class="tl-summary"><span data-summary></span><a href="#" class="tl-change" data-change>Change</a></div>
                <div class="tl-body">
                    <div class="btn-group flex-wrap" role="group" aria-label="Reason">
                        @foreach(VatssaTerminal::REASONS as $key => $label)
                            <input type="radio" class="btn-check" name="reason" id="reason_{{ $key }}" value="{{ $key }}" autocomplete="off" @checked(old('reason', $reason) === $key) data-reason>
                            <label class="btn btn-outline-primary" for="reason_{{ $key }}">{{ $label }}</label>
                        @endforeach
                    </div>
                    @error('reason')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                </div>
            </div>
        </section>

        {{-- Step 3: the details the reason needs --}}
        <section class="tl-row tl-step" data-step="details">
            <span class="tl-label" data-details-title>Details</span>
            <div>
                <div class="tl-summary"><span data-summary></span><a href="#" class="tl-change" data-change>Change</a></div>
                <div class="tl-body">
                    {{-- Rating update: copied into the Rating changed action --}}
                    <div data-show-reason="rating_update">
                        <div class="d-flex flex-wrap gap-2 align-items-center">
                            <select class="form-select" style="width: 7rem" aria-label="Rating before" data-rating="from">
                                <option value="">From</option>
                                @foreach($ratings as $rating)<option @selected(($oldActions['rating_change']['from'] ?? '') === $rating)>{{ $rating }}</option>@endforeach
                            </select>
                            <span class="text-secondary">→</span>
                            <select class="form-select" style="width: 7rem" aria-label="Rating after" data-rating="to">
                                <option value="">To</option>
                                @foreach($ratings as $rating)<option @selected(($oldActions['rating_change']['to'] ?? '') === $rating)>{{ $rating }}</option>@endforeach
                            </select>
                            <div class="form-check ms-2 mb-0">
                                <input class="form-check-input" type="checkbox" id="r_ft" data-rating="fast_track" @checked(($oldActions['rating_change']['fast_track'] ?? '') === '1')>
                                <label class="form-check-label" for="r_ft">Fast track</label>
                            </div>
                        </div>
                        <input inputmode="numeric" class="form-control mt-2" style="width: 15rem" placeholder="Requested by (VATSIM ID)" aria-label="Requested by" data-rating="requested_by" value="{{ $oldActions['rating_change']['requested_by'] ?? '' }}">
                    </div>

                    <div data-show-reason="other" style="max-width: 36rem">
                        <input id="reason_other" name="reason_other" aria-label="Why was it opened?" class="form-control @error('reason_other') is-invalid @enderror" value="{{ old('reason_other') }}" maxlength="255" placeholder="Why was it opened?">
                        @error('reason_other')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>

                    <div data-show-reason="transfer_in">
                        <span class="form-label small text-secondary d-block mb-1">Coming from</span>
                        <div class="d-flex flex-wrap gap-2">
                            <input id="previous_region" name="previous_region" aria-label="Previous region" class="form-control text-uppercase @error('previous_region') is-invalid @enderror" style="width: 7rem" value="{{ old('previous_region', 'EMEA') }}" maxlength="8" placeholder="Region">
                            <input id="previous_division" name="previous_division" aria-label="Previous division" class="form-control text-uppercase @error('previous_division') is-invalid @enderror" style="width: 7rem" value="{{ old('previous_division') }}" maxlength="10" placeholder="Division">
                            <input id="previous_subdivision" name="previous_subdivision" aria-label="Previous subdivision" class="form-control text-uppercase" style="width: 9rem" value="{{ old('previous_subdivision') }}" maxlength="10" placeholder="Subdivision">
                        </div>
                        @error('previous_division')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                        <p class="text-warning mt-2 mb-0" id="notEmea" hidden>Not from EMEA. This is denied, referred to myVATSIM, and marked opened in error.</p>

                        <div class="tl-sub" id="transferDecision">
                            <span class="form-label small text-secondary d-block mb-1">Decision</span>
                            <div class="btn-group" role="group" aria-label="Decision">
                                <input type="radio" class="btn-check" name="decision" id="td_approved" value="approved" autocomplete="off" @checked(old('reason') === 'transfer_in' && old('decision') === 'approved') data-decision>
                                <label class="btn btn-outline-success" for="td_approved">Approve</label>
                                <input type="radio" class="btn-check" name="decision" id="td_denied" value="denied" autocomplete="off" @checked(old('reason') === 'transfer_in' && old('decision') === 'denied') data-decision>
                                <label class="btn btn-outline-danger" for="td_denied">Deny</label>
                            </div>
                            <div class="form-text">Approve means the email matches, the disciplinary history is acceptable, and you have done the transfer.</div>
                            @if(old('reason') === 'transfer_in')@error('decision')<div class="text-danger small">{{ $message }}</div>@enderror @endif

                            <div class="tl-sub" id="denyBox" style="max-width: 36rem">
                                <select id="deny_reason" name="deny_reason" aria-label="Why denied?" class="form-select @error('deny_reason') is-invalid @enderror">
                                    <option value="">Why denied?</option>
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

                    <div data-show-reason="visiting">
                        <div class="btn-group" role="group" aria-label="Visiting request">
                            <input type="radio" class="btn-check" name="decision" id="vd_accepted" value="accepted" autocomplete="off" @checked(old('reason') === 'visiting' && old('decision') === 'accepted') data-decision>
                            <label class="btn btn-outline-success" for="vd_accepted">Accepted</label>
                            <input type="radio" class="btn-check" name="decision" id="vd_not_accepted" value="not_accepted" autocomplete="off" @checked(old('reason') === 'visiting' && old('decision') === 'not_accepted') data-decision>
                            <label class="btn btn-outline-danger" for="vd_not_accepted">Not accepted</label>
                        </div>
                        <div class="form-text">Not accepted means disciplinary history rules it out.</div>
                        @if(old('reason') === 'visiting')@error('decision')<div class="text-danger small">{{ $message }}</div>@enderror @endif
                    </div>

                    <div class="text-danger small mt-2" data-details-error hidden></div>
                    <button type="button" class="btn btn-primary tl-next" data-next>Continue</button>
                </div>
            </div>
        </section>

        {{-- Step 4: what was done in the terminal, filled in from the reason --}}
        <section class="tl-row tl-step" data-step="done">
            <span class="tl-label">Done in the terminal</span>
            <div>
                <div class="tl-body">
                    <div data-comment-block>
                        <div class="d-flex flex-wrap gap-2 align-items-start" style="max-width: 40rem">
                            <select name="actions[comment][comment_code]" aria-label="Comment added" class="form-select flex-grow-1 @error('actions.comment.comment_code') is-invalid @enderror" style="width: auto" data-comment-select>
                                <option value="">Which comment did you add?</option>
                                @foreach($comments as $comment)
                                    <option value="{{ $comment->code }}" data-text="{{ $comment->text }}" @selected(($commentRow['comment_code'] ?? '') === $comment->code)>{{ $comment->code }} · {{ $comment->label }}</option>
                                @endforeach
                                <option value="other" @selected(($commentRow['comment_code'] ?? '') === 'other')>Other</option>
                            </select>
                            <button type="button" class="btn btn-outline-primary text-nowrap" data-copy>Copy comment</button>
                        </div>
                        @error('actions.comment.comment_code')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
                        <p class="tl-comment-text mt-2" data-comment-text></p>
                        <textarea name="actions[comment][comment_text]" rows="2" aria-label="Your comment" class="form-control mt-2 @error('actions.comment.comment_text') is-invalid @enderror" style="max-width: 40rem" maxlength="1000"
                                  placeholder="The comment, as you add it in the terminal" data-comment-own>{{ $commentRow['comment_text'] ?? '' }}</textarea>
                        @error('actions.comment.comment_text')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>

                    <ul class="tl-also" data-also></ul>

                    <details class="tl-rare" data-more @if($errors->has('actions.*')) open @endif>
                        <summary>More actions</summary>
                        <div class="mt-2">
                            <div class="tl-action">
                                <div class="form-check mb-0">
                                    <input class="form-check-input" type="checkbox" name="actions[comment][on]" value="1" id="a_comment" @checked(($commentRow['on'] ?? '') === '1') data-action-toggle="comment">
                                    <label class="form-check-label" for="a_comment">Comment added</label>
                                </div>
                            </div>
                            @foreach($otherActions as $type => $spec)
                                @php($row = $oldActions[$type] ?? [])
                                <div class="tl-action" data-action>
                                    <div class="form-check mb-0">
                                        <input class="form-check-input" type="checkbox" name="actions[{{ $type }}][on]" value="1" id="a_{{ $type }}" @checked(($row['on'] ?? '') === '1') data-action-toggle="{{ $type }}">
                                        <label class="form-check-label" for="a_{{ $type }}"><span data-action-label>{{ $spec['label'] }}</span>@unless($spec['used'])<span class="text-secondary small"> · not normally used</span>@endunless</label>
                                    </div>
                                    <div class="tl-action-fields" data-action-fields>
                                        @if(in_array('from', $spec['fields'], true))
                                            <div class="d-flex gap-2 align-items-center">
                                                @foreach(['from' => 'From', 'to' => 'To'] as $field => $fieldLabel)
                                                    @if(! $loop->first)<span class="text-secondary">→</span>@endif
                                                    @if($type === 'rating_change')
                                                        <select name="actions[{{ $type }}][{{ $field }}]" class="form-select form-select-sm @error("actions.$type.to") is-invalid @enderror" style="width: 7rem" aria-label="{{ $fieldLabel }}" data-field="{{ $type }}.{{ $field }}">
                                                            <option value="">{{ $fieldLabel }}</option>
                                                            @foreach($ratings as $rating)<option @selected(($row[$field] ?? '') === $rating)>{{ $rating }}</option>@endforeach
                                                        </select>
                                                    @else
                                                        <input name="actions[{{ $type }}][{{ $field }}]" class="form-control form-control-sm text-uppercase @error("actions.$type.to") is-invalid @enderror" style="width: 7rem" placeholder="{{ $fieldLabel }}"
                                                               value="{{ $row[$field] ?? '' }}" maxlength="20" aria-label="{{ $fieldLabel }}" data-field="{{ $type }}.{{ $field }}">
                                                    @endif
                                                @endforeach
                                                @if(in_array('fast_track', $spec['fields'], true))
                                                    <div class="form-check mb-0 ms-2">
                                                        <input class="form-check-input" type="checkbox" name="actions[{{ $type }}][fast_track]" value="1" id="a_ft" @checked(($row['fast_track'] ?? '') === '1') data-field="{{ $type }}.fast_track">
                                                        <label class="form-check-label" for="a_ft">Fast track</label>
                                                    </div>
                                                @endif
                                            </div>
                                            @error("actions.$type.to")<div class="text-danger small">{{ $message }}</div>@enderror
                                        @endif
                                        @if(in_array('fast_track', $spec['fields'], true))
                                            <input name="actions[{{ $type }}][requested_by]" inputmode="numeric" aria-label="Requested by" class="form-control form-control-sm mt-2 @error("actions.$type.requested_by") is-invalid @enderror" style="width: 15rem" placeholder="Requested by (VATSIM ID)" value="{{ $row['requested_by'] ?? '' }}" data-field="{{ $type }}.requested_by">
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
                        </div>
                    </details>

                    <div class="tl-sub" style="max-width: 40rem">
                        <label for="notes" class="form-label">Notes</label>
                        <textarea id="notes" name="notes" rows="2" class="form-control" maxlength="5000">{{ old('notes') }}</textarea>
                    </div>

                    <div class="d-flex gap-2 tl-next">
                        <button class="btn btn-success">Save</button>
                        <a href="{{ route('vatssa.terminal.index') }}" class="btn btn-link">Cancel</a>
                    </div>
                </div>
            </div>
        </section>
    </div>
</div>
</form>

<script>
(function () {
    var form = document.getElementById('terminalForm');
    var suggest = @json($suggest);
    var owner = @json($owner);
    var reasonLabels = @json(VatssaTerminal::REASONS);
    var order = ['member', 'reason', 'details', 'done'];
    var steps = {};
    order.forEach(function (key) { steps[key] = form.querySelector('[data-step="' + key + '"]'); });
    var q = function (sel) { return form.querySelector(sel); };
    var region = q('#previous_region');
    var lastSignature = null;

    function reason() { var r = q('[data-reason]:checked'); return r ? r.value : ''; }
    function hasDetails(r) { return r !== '' && r !== 'staff_check'; }
    function decision() { var d = q('[data-show-reason="' + reason() + '"] [data-decision]:checked'); return d ? d.value : ''; }
    function notEmea() { return reason() === 'transfer_in' && region.value.trim() !== '' && region.value.trim().toUpperCase() !== 'EMEA'; }
    function rating(f) { var el = q('[data-rating="' + f + '"]'); return el.type === 'checkbox' ? el.checked : el.value.trim(); }
    function toggle(type) { return q('[data-action-toggle="' + type + '"]'); }
    function field(name) { return q('[data-field="' + name + '"]'); }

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
        if (target === 'done') { fillActions(); }
        refresh();
        summaries();
        var first = steps[target].querySelector('.tl-body input:not([type=hidden]):not([disabled]), .tl-body select:not([disabled])');
        if (first && target !== 'reason') { first.focus({ preventScroll: true }); }
    }

    function summaries() {
        steps.member.querySelector('[data-summary]').textContent = q('#cid').value.trim() + ' · ' + q('#opened_at').value.replace('T', ' ')
            + (q('#opened_in_error').checked ? ' · opened in error' : '');
        steps.reason.querySelector('[data-summary]').textContent = reasonLabels[reason()] || '';
        var r = reason(), text = '';
        if (r === 'rating_update') { text = rating('from') + ' → ' + rating('to') + (rating('fast_track') ? ', fast track' : ''); }
        if (r === 'other') { text = q('#reason_other').value; }
        if (r === 'transfer_in') {
            var from = [region.value, q('#previous_division').value].filter(Boolean).join(' / ').toUpperCase();
            var deny = q('#deny_reason').selectedOptions[0];
            text = from + ' · ' + (notEmea() ? 'denied, not from EMEA' : (decision() === 'approved' ? 'approved' : 'denied, ' + (deny ? deny.text.toLowerCase() : '')));
        }
        if (r === 'visiting') { text = decision() === 'accepted' ? 'Accepted' : 'Not accepted'; }
        steps.details.querySelector('[data-summary]').textContent = text;
        steps.details.querySelector('[data-details-title]').textContent = { rating_update: 'Rating', transfer_in: 'Transfer', visiting: 'Visiting request', other: 'Why' }[r] || 'Details';
    }

    function detailsError() {
        var r = reason();
        if (r === 'rating_update' && (!rating('from') || !rating('to') || rating('from') === rating('to'))) { return 'Pick the rating before and after.'; }
        if (r === 'other' && !q('#reason_other').value.trim()) { return 'Say why the profile was opened.'; }
        if (r === 'transfer_in') {
            if (!region.value.trim() || !q('#previous_division').value.trim()) { return 'Give the region and division they are coming from.'; }
            if (!notEmea() && !decision()) { return 'Approve or deny the transfer.'; }
            if (!notEmea() && decision() === 'denied' && !q('#deny_reason').value) { return 'Say why it was denied.'; }
            if (!notEmea() && q('#deny_reason').value === 'other' && decision() === 'denied' && !q('#deny_other').value.trim()) { return 'Write the reason for the email.'; }
            if (q('#send_email').checked && !q('#email').value.trim()) { return 'Give the address the request came from, or untick the email.'; }
        }
        if (r === 'visiting' && !decision()) { return 'Accepted or not accepted?'; }
        return '';
    }

    // The actions the reason implies. Rebuilt only when the earlier steps change, so edits
    // made under More actions survive going back and forth.
    function fillActions() {
        var r = reason(), d = notEmea() ? 'denied' : decision();
        var sig = [r, d, q('#deny_reason').value, rating('from'), rating('to'), rating('fast_track'), rating('requested_by'), q('#previous_division').value].join('|');
        if (sig === lastSignature) { return; }
        lastSignature = sig;

        form.querySelectorAll('[data-action-toggle]').forEach(function (cb) { cb.checked = false; });
        toggle('comment').checked = true;
        var code = '';
        if (r === 'rating_update') {
            toggle('rating_change').checked = true;
            field('rating_change.from').value = rating('from');
            field('rating_change.to').value = rating('to');
            field('rating_change.fast_track').checked = rating('fast_track');
            field('rating_change.requested_by').value = rating('requested_by');
            code = suggest.rating[(rating('fast_track') ? 'FT:' : '') + rating('from') + '>' + rating('to')] || '';
        } else if (r === 'transfer_in') {
            if (d === 'approved') {
                toggle('division_change').checked = true;
                field('division_change.from').value = q('#previous_division').value.toUpperCase();
                field('division_change.to').value = owner;
            } else {
                code = (!notEmea() && q('#deny_reason').value === 'disciplinary' ? suggest.transfer_denied_disciplinary : suggest.transfer_denied) || '';
            }
        } else if (r === 'visiting' || r === 'staff_check') {
            code = suggest[r] || '';
        }
        q('[data-comment-select]').value = code;
    }

    function refresh() {
        var r = reason();
        form.querySelectorAll('[data-show-reason]').forEach(function (box) {
            var on = box.getAttribute('data-show-reason') === r;
            box.hidden = !on;
            box.querySelectorAll('input, select, textarea').forEach(function (el) { el.disabled = !on; });
        });
        q('#notEmea').hidden = !notEmea();
        q('#transferDecision').hidden = notEmea();
        var td = q('#transferDecision [data-decision]:checked');
        q('#denyBox').hidden = !(td && td.value === 'denied');
        q('#deny_other').hidden = q('#deny_reason').value !== 'other';
        q('#emailBox').hidden = !q('#send_email').checked;

        form.querySelectorAll('[data-action]').forEach(function (box) {
            box.querySelector('[data-action-fields]').hidden = !box.querySelector('[data-action-toggle]').checked;
        });

        // The comment block follows the Comment added tick.
        var commentOn = toggle('comment').checked;
        var select = q('[data-comment-select]');
        var own = select.value === 'other';
        var option = select.selectedOptions[0];
        var preset = option ? option.getAttribute('data-text') : null;
        q('[data-comment-block]').hidden = !commentOn;
        select.disabled = !commentOn;
        q('[data-comment-own]').hidden = !own;
        q('[data-comment-own]').disabled = !commentOn || !own;
        q('[data-comment-text]').hidden = !preset;
        q('[data-comment-text]').textContent = preset || '';
        q('[data-copy]').disabled = !(preset || (own && q('[data-comment-own]').value.trim()));

        // What else will be recorded, in words.
        var also = q('[data-also]');
        also.innerHTML = '';
        form.querySelectorAll('[data-action]').forEach(function (box) {
            var cb = box.querySelector('[data-action-toggle]');
            if (!cb.checked) { return; }
            var type = cb.getAttribute('data-action-toggle');
            var text = box.querySelector('[data-action-label]').textContent.trim();
            var from = field(type + '.from'), to = field(type + '.to');
            if (from && to && (from.value || to.value)) { text += ' ' + from.value + ' → ' + to.value; }
            var ft = field(type + '.fast_track');
            if (ft && ft.checked) { text += ', fast track'; }
            var li = document.createElement('li');
            li.textContent = text;
            also.appendChild(li);
        });
    }

    form.addEventListener('click', function (e) {
        var next = e.target.closest('[data-next]');
        if (next) {
            var step = next.closest('[data-step]').getAttribute('data-step');
            if (step === 'member') {
                var ok = /^\d{6,8}$/.test(q('#cid').value.trim());
                q('#cid').classList.toggle('is-invalid', !ok);
                if (ok) { go(reason() ? (hasDetails(reason()) ? 'details' : 'done') : 'reason'); }
            }
            if (step === 'details') {
                var err = detailsError();
                var box = q('[data-details-error]');
                box.textContent = err;
                box.hidden = !err;
                if (!err) { go('done'); }
            }
        }
        var change = e.target.closest('[data-change]');
        if (change) { e.preventDefault(); go(change.closest('[data-step]').getAttribute('data-step')); }
    });

    form.addEventListener('change', function (e) {
        if (e.target.matches('[data-reason]')) { go(hasDetails(reason()) ? 'details' : 'done'); return; }
        refresh();
    });
    form.addEventListener('input', function (e) { if (e.target === region || e.target.matches('[data-comment-own]')) { refresh(); } });
    q('#cid').addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); steps.member.querySelector('[data-next]').click(); } });

    q('[data-copy]').addEventListener('click', function (e) {
        var select = q('[data-comment-select]');
        var text = select.value === 'other' ? q('[data-comment-own]').value.trim() : q('[data-comment-text]').textContent;
        if (!text || !navigator.clipboard) { return; }
        navigator.clipboard.writeText(text).then(function () {
            e.target.textContent = 'Copied';
            setTimeout(function () { e.target.textContent = 'Copy comment'; }, 1500);
        });
    });

    // After a failed save, open every step so each error is in view.
    if (form.getAttribute('data-has-errors') === '1') {
        lastSignature = 'kept';
        order.forEach(function (key) { steps[key].hidden = key === 'details' && !hasDetails(reason()); steps[key].classList.add('is-active'); });
        refresh();
    } else {
        go('member');
    }
})();
</script>
@endsection
