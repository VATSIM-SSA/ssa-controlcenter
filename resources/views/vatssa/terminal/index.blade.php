@extends('layouts.app')

@section('title', 'Terminal log')

@section('content')
<div class="card shadow mb-4">
    <div class="card-header bg-primary py-3 d-flex flex-row align-items-center justify-content-between">
        <h6 class="m-0 fw-bold text-white">Terminal log</h6>
        @can('vatssa.terminal.log')
            <a href="{{ route('vatssa.terminal.create') }}" class="btn btn-light btn-sm"><i class="fas fa-plus"></i> Log a terminal profile opened</a>
        @endcan
    </div>
    <div class="card-body border-bottom">
        <form method="get" class="row g-2 align-items-end" data-live-filter>
            <div class="col-sm-3 col-lg-2">
                <label for="fCid" class="form-label small fw-bold mb-1">CID or name</label>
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
                {{-- Filters apply as you type or pick; the button is only there without JavaScript. --}}
                <noscript><button class="btn btn-primary btn-sm">Filter</button></noscript>
                <a href="{{ route('vatssa.terminal.index') }}" class="btn btn-link btn-sm" data-clear @unless(array_filter($filters)) hidden @endunless>Clear</a>
            </div>
        </form>
    </div>
    <div data-results>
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
</div>

<script>
(function () {
    // Live filters: fetch the same page with the form's values and swap in the results, so typing
    // and picking filter at once without losing focus. The address bar follows, so a filtered view
    // can still be shared or bookmarked.
    var form = document.querySelector('[data-live-filter]');
    var results = document.querySelector('[data-results]');
    var clear = form.querySelector('[data-clear]');
    var timer = null, latest = 0;

    function apply() {
        var params = new URLSearchParams(new FormData(form));
        Array.from(params.keys()).forEach(function (k) { if (!params.get(k)) { params.delete(k); } });
        var url = form.action.split('?')[0] + (params.toString() ? '?' + params.toString() : '');
        var mine = ++latest;
        results.style.opacity = '.6';
        fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.text(); })
            .then(function (html) {
                if (mine !== latest) { return; } // a newer search has already gone out
                var fresh = new DOMParser().parseFromString(html, 'text/html').querySelector('[data-results]');
                if (fresh) { results.innerHTML = fresh.innerHTML; }
                results.style.opacity = '';
                history.replaceState(null, '', url);
                clear.hidden = params.toString() === '';
            })
            .catch(function () { results.style.opacity = ''; });
    }

    form.addEventListener('input', function (e) {
        if (e.target.tagName === 'INPUT') { clearTimeout(timer); timer = setTimeout(apply, 300); }
    });
    form.addEventListener('change', function (e) { if (e.target.tagName === 'SELECT') { apply(); } });
    form.addEventListener('submit', function (e) { e.preventDefault(); clearTimeout(timer); apply(); });
})();
</script>
@endsection
