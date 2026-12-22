@extends('layouts.app')

@section('title', 'Query user')

@section('content')
{{-- VATSSA (22 Dec): built for membership staff before a transfer or a visit. The facts they decide on come first and
     large (division, rating, hours on that rating, time since the last rating change), the actions next to them, then
     the rest of the public record and the Terminal log. Typing a name or part of a CID suggests CC profiles. --}}
@include('vatssa.theory._style')
@php
    $qFmtHours = fn ($h) => $h === null ? '–' : number_format((float) $h, $h >= 100 ? 0 : 1) . ' h';
    $m = ($result['status'] ?? null) === 'found' ? $result['member'] : null;
    $qHours = $m['hours'] ?? null;
    $qRatingHours = $m && $qHours ? ($qHours['by_rating'][$m['rating']] ?? null) : null;
    $qChange = $m && $m['last_rating_change'] ? \Illuminate\Support\Carbon::parse($m['last_rating_change']) : null;
    $qSuspended = $m && $m['suspended_until'] && \Illuminate\Support\Carbon::parse($m['suspended_until'])->isFuture();
    $qOurs = $m && $m['division'] === config('app.owner_code');
    // TVCP v3.0: 50 hours on the current rating (4.2, 6.1(b)); the 90-day mark membership staff check (22 Dec).
    $qDays = $qChange ? (int) $qChange->copy()->startOfDay()->diffInDays(today(), true) : null;
    $qFewHours = $qHours && ($qRatingHours ?? 0) < 50;
    $qRecent = $qDays !== null && $qDays < 90;
@endphp
<style>
    .vq-search { position: relative; max-width: 34rem; }
    .vq-suggest { position: absolute; z-index: 1050; left: 0; right: 0; top: calc(100% + .25rem); background: var(--bs-body-bg); border: 1px solid var(--bs-border-color); border-radius: .5rem; box-shadow: 0 .5rem 1.25rem rgba(0,0,0,.25); overflow: hidden; }
    .vq-suggest button { display: flex; justify-content: space-between; gap: 1rem; width: 100%; border: 0; background: transparent; padding: .55rem .9rem; text-align: left; color: var(--bs-body-color); }
    .vq-suggest button:hover, .vq-suggest button.on { background: rgba(1,151,176,.15); }
    .vq-suggest .cid { font-family: var(--bs-font-monospace); color: var(--bs-secondary-color); }
    .vq-who { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 1rem; }
    .vq-who .name { font-size: 1.35rem; font-weight: 700; color: var(--bs-emphasis-color); }
    .vq-who .sub { color: var(--bs-secondary-color); }
    .vq-actions { display: flex; flex-wrap: wrap; gap: .5rem; }
    .vq-actions .btn { padding: .6rem 1.1rem; font-weight: 600; }
    .vq-facts { display: flex; flex-wrap: wrap; gap: 1rem 3rem; margin: 1.5rem 0 0; }
    .vq-facts dt { font-size: .72rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--bs-secondary-color); }
    .vq-facts dd { margin: .1rem 0 0; font-size: 1.9rem; font-weight: 700; line-height: 1.1; color: var(--bs-emphasis-color); font-variant-numeric: tabular-nums; }
    .vq-facts dd small { display: block; font-size: .8rem; font-weight: 400; color: var(--bs-secondary-color); margin-top: .2rem; }
    .vq-facts dd .unit { font-size: 1rem; font-weight: 500; color: var(--bs-secondary-color); }
    .vq-facts .ours { color: #3fb37f; }
    .vq-facts .bad, .vq-facts .bad .unit { color: #e5484d; }
    .vq-more { display: flex; flex-wrap: wrap; gap: .75rem 3rem; margin: 1.5rem 0 0; padding-top: 1rem; border-top: 1px solid var(--bs-border-color); }
    .vq-more dt { font-size: .72rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--bs-secondary-color); }
    .vq-more dd { margin: .15rem 0 0; font-weight: 600; color: var(--bs-emphasis-color); }
    .vq-result.loading { opacity: 0; transition: opacity .1s; }
    .vq-loading { color: var(--bs-secondary-color); }
    .vq-chip { display: inline-flex; align-items: center; gap: .4rem; border: 1px solid var(--bs-border-color); border-radius: 999px; padding: .1rem .2rem .1rem .65rem; margin: .15rem .3rem 0 0; font-size: .85rem; }
    .vq-chip i { font-style: normal; font-weight: 500; background: rgba(1,151,176,.15); border-radius: 999px; padding: .05rem .5rem; font-size: .8rem; }
    @media (max-width: 600px) { .vq-facts { gap: 1rem 2rem; } .vq-facts > div { min-width: calc(50% - 1rem); } }
</style>

<div class="card shadow mb-4">
    <div class="card-body">
        <form method="get" class="vq-search" id="vqForm" autocomplete="off">
            <label for="qCid" class="form-label fw-semibold mb-1">VATSIM CID or name</label>
            <div class="d-flex gap-2">
                <input id="qCid" name="cid" class="form-control form-control-lg @error('cid') is-invalid @enderror" placeholder="e.g. 1768227 or a name in CC" value="{{ old('cid', $cid) }}" autofocus>
                <button class="btn btn-primary btn-lg text-nowrap" id="vqGo" @if($cid && ($result['status'] ?? null) === 'found') hidden @endif><i class="fas fa-magnifying-glass me-1"></i> Look up</button>
            </div>
            <div class="vq-suggest" id="vqSuggest" hidden></div>
            @error('cid')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
        </form>

        <div class="vq-loading mt-4" id="vqLoading" hidden><i class="fas fa-spinner fa-spin me-1"></i> Looking up…</div>
        @if($result)
        <div class="vq-result" id="vqResult" data-cid="{{ $cid }}" @if(($result['status'] ?? null) === 'found') data-found="1" @endif>
            <hr class="my-4">
            @switch($result['status'])
                @case('found')
                    <div class="vq-who">
                        <div>
                            <div class="name">{{ $ccUser?->name ?? 'CID ' . $m['cid'] }}</div>
                            <div class="sub">@if($ccUser)<span class="font-monospace">{{ $m['cid'] }}</span>@else No Control Center profile @endif</div>
                        </div>
                        <div class="vq-actions">
                            @if($ccUser)<a href="{{ route('user.show', $ccUser->id) }}" class="btn btn-primary"><i class="fas fa-user me-1"></i> Open member page</a>@endif
                            @can('vatssa.terminal.log')<a href="{{ route('vatssa.terminal.create', ['cid' => $m['cid']]) }}" class="btn btn-success"><i class="fas fa-terminal me-1"></i> Log a terminal profile opened</a>@endcan
                            <a href="https://stats.vatsim.net/stats/{{ $m['cid'] }}" target="_blank" rel="noopener" class="btn btn-outline-secondary"><i class="fas fa-chart-simple me-1"></i> VATSIM stats</a>
                        </div>
                    </div>

                    <dl class="vq-facts">
                        <div><dt>Division</dt><dd class="{{ $qOurs ? 'ours' : '' }}">{{ $m['division'] ?? '–' }}<small>{{ $m['region'] ?? '' }}{{ $m['subdivision'] ? ' · ' . $m['subdivision'] : '' }}</small></dd></div>
                        <div><dt>ATC rating</dt><dd class="{{ $qSuspended ? 'bad' : '' }}">{{ $m['rating'] ?? '–' }}@if($qSuspended)<small class="text-danger">Suspended until {{ \Illuminate\Support\Carbon::parse($m['suspended_until'])->toEuropeanDate() }}</small>@endif</dd></div>
                        <div><dt>Hours as {{ $m['rating'] ?? '–' }}</dt><dd class="{{ $qFewHours ? 'bad' : '' }}">{{ $qHours ? rtrim(rtrim(number_format((float) ($qRatingHours ?? 0), 1), '0'), '.') : '–' }}@if($qHours)<span class="unit"> h</span>@endif<small>{{ $qHours ? $qFmtHours($qHours['atc']) . ' controlling in total' : 'VATSIM did not send hours' }}</small></dd></div>
                        <div><dt>Since last rating change</dt><dd class="{{ $qRecent ? 'bad' : '' }}">{{ $qDays ?? '–' }}@if($qDays !== null)<span class="unit"> days</span>@endif<small>{{ $qChange ? $qChange->toEuropeanDate() : 'Never changed' }}</small></dd></div>
                    </dl>

                    <dl class="vq-more">
                        <div><dt>Registered</dt><dd>{{ $m['registered'] ? \Illuminate\Support\Carbon::parse($m['registered'])->toEuropeanDate() : '–' }}</dd></div>
                        <div><dt>Pilot rating</dt><dd>@if($m['pilot_rating'])<span class="vq-chip">{{ $m['pilot_rating'] }}@if($qHours)<i>{{ $qFmtHours($qHours['pilot']) }}</i>@endif</span>@else – @endif</dd></div>
                        <div><dt>Military rating</dt><dd>{{ $m['military_rating'] ?? '–' }}</dd></div>
                        <div><dt>Controlling hours per rating</dt><dd>@forelse(collect($qHours['by_rating'] ?? [])->filter(fn ($h) => $h > 0) as $r => $h)<span class="vq-chip">{{ $r }}<i>{{ $qFmtHours($h) }}</i></span>@empty – @endforelse</dd></div>
                    </dl>
                    <div class="small vt-muted mt-3">Fetched {{ \Illuminate\Support\Carbon::parse($result['fetched_at'])->diffForHumans() }}.</div>
                    @break
                @case('missing')
                    <p class="mb-0">VATSIM has no member with ID {{ $cid }}.</p>
                    @break
                @case('wait')
                    <p class="mb-0 text-warning">VATSIM has asked Control Center to slow down. Try again in a minute.</p>
                    @break
                @default
                    <p class="mb-0 text-danger">VATSIM did not answer. Try again in a minute.</p>
            @endswitch
        </div>
        @endif
    </div>
</div>

@if($terminal !== null)
    <x-vatssa.card id="vqTerminal" :title="'Terminal log for ' . $cid" icon="fa-terminal" :count="$terminal->count()" :bodyClass="$terminal->isEmpty() ? 'p-3' : 'p-0'">
        <x-slot:actions>
            @can('vatssa.terminal.log')<a href="{{ route('vatssa.terminal.create', ['cid' => $cid]) }}" class="btn btn-light btn-sm"><i class="fas fa-plus me-1"></i> Log a terminal profile opened</a>@endcan
        </x-slot:actions>
        @if($terminal->isEmpty())
            <p class="mb-0">Never opened in the terminal.</p>
        @else
            <table class="table table-hover vt-table mb-0"><tbody>
            @foreach($terminal as $query)
                <tr><td class="text-nowrap"><a href="{{ route('vatssa.terminal.show', $query) }}">{{ $query->opened_at->toEuropeanDate() }}</a></td>
                    <td>@include('vatssa.terminal._reason')</td><td>@include('vatssa.terminal._actions')</td></tr>
            @endforeach
            </tbody></table>
        @endif
    </x-vatssa.card>
@endif

<script>
(function () {
    // CC profiles as you type: a name or part of a CID (the top search bar's lookup). Enter or a click picks one.
    var input = document.getElementById('qCid'), box = document.getElementById('vqSuggest'), form = document.getElementById('vqForm');
    var timer = null, items = [], on = -1;
    function render() {
        box.innerHTML = '';
        items.forEach(function (u, i) {
            var b = document.createElement('button');
            b.type = 'button'; b.className = i === on ? 'on' : '';
            var n = document.createElement('span'); n.textContent = u.name;
            var c = document.createElement('span'); c.className = 'cid'; c.textContent = u.id;
            b.appendChild(n); b.appendChild(c);
            b.addEventListener('mousedown', function (e) { e.preventDefault(); pick(u); });
            box.appendChild(b);
        });
        box.hidden = items.length === 0;
    }
    function pick(u) { input.value = u.id; box.hidden = true; clearOld(); form.submit(); }
    input.addEventListener('input', function () {
        clearTimeout(timer);
        var q = input.value.trim();
        if (q.length < 2) { items = []; render(); return; }
        timer = setTimeout(function () {
            fetch("{{ route('user.search') }}?query=" + encodeURIComponent(q), { headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.ok ? r.text() : ''; })
                .then(function (t) { try { items = t ? JSON.parse(t) : []; } catch (e) { items = []; } on = -1; render(); })
                .catch(function () { items = []; render(); });
        }, 200);
    });
    input.addEventListener('keydown', function (e) {
        if (box.hidden) { return; }
        if (e.key === 'ArrowDown') { on = Math.min(items.length - 1, on + 1); render(); e.preventDefault(); }
        else if (e.key === 'ArrowUp') { on = Math.max(0, on - 1); render(); e.preventDefault(); }
        else if (e.key === 'Escape') { box.hidden = true; }
    });
    var go = document.getElementById('vqGo'), shown = document.getElementById('vqResult'), loading = document.getElementById('vqLoading');
    var shownCid = shown && shown.dataset.found ? shown.dataset.cid : '';
    // Look up only appears once the box no longer holds the person already shown (22 Dec).
    input.addEventListener('input', function () { go.hidden = shownCid !== '' && input.value.trim() === shownCid; });
    function clearOld() { if (shown) { shown.remove(); shown = null; } var t = document.getElementById('vqTerminal'); if (t) { t.remove(); } loading.hidden = false; go.hidden = true; }
    form.addEventListener('submit', function (e) {
        // A name typed: take the highlighted (or first) suggestion's CID, since VATSIM is asked by CID.
        if (!/^\d+$/.test(input.value.trim()) && items.length) { e.preventDefault(); pick(items[on >= 0 ? on : 0]); return; }
        clearOld();
    });
    input.addEventListener('blur', function () { setTimeout(function () { box.hidden = true; }, 150); });
})();
</script>
@endsection
