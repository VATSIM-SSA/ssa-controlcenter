{{-- VATSSA (22 Dec): the member page in the training page's layout. A header with who the member is, the facts that
     matter large and the rest folded; the buttons on the right; then one box with a tab per section. Included from
     user/show.blade.php while the theory stage is on; the sections are the same partials the old layout uses.
     The scripts at the end of user/show (VATSIM hours into #vatsim-data, the activity chart, endorsement dates) still run. --}}
@include('vatssa.theory._style')
@php
    use App\Services\VatssaDiscordGate;

    $mpName = $user->first_name . ' ' . $user->last_name;
    $mpCopy = fn ($v, $what) => ' <button type="button" class="btn btn-link btn-sm p-0 vt-copy" data-copy="' . e($v) . '" title="Copy ' . $what . '"><i class="fas fa-copy"></i></button>';
    $mpHours = fn ($h) => ($h >= 10) ? round($h) : round($h, 1);
    $mpDiscord = app(VatssaDiscordGate::class)->status($user->id);
    $mpDiscordPill = match ($mpDiscord) {
        VatssaDiscordGate::IN => '<span class="vt-pill passed"><i class="fab fa-discord"></i>On Discord</span>',
        VatssaDiscordGate::UNKNOWN => '<span class="vt-pill muted"><i class="fab fa-discord"></i>Not checked yet</span>',
        VatssaDiscordGate::LEFT => '<span class="vt-pill danger"><i class="fab fa-discord"></i>Left Discord</span>',
        default => '<span class="vt-pill danger"><i class="fab fa-discord"></i>Not on Discord</span>',
    };
    $mpActive = $user->isVisiting()
        ? '<span class="vt-pill passed"><i class="far fa-circle-check"></i>Visiting</span>'
        : '<span class="vt-pill ' . ($user->isAtcActive() ? 'passed' : 'danger') . '"><i class="fas fa-circle-' . ($user->isAtcActive() ? 'check' : 'xmark') . '"></i>' . $mpHours($totalHours) . ' hours</span>';
    $mpKey = array_filter([
        ['CID', '<span class="font-monospace">' . e($user->id) . '</span>' . $mpCopy($user->id, 'CID')],
        ['Rating', e($user->rating_short)],
        [config('app.mode') == 'subdivision' ? 'Sub/Division' : 'Division', e(config('app.mode') == 'subdivision' ? $user->division . ' / ' . $user->subdivision : $user->division)],
        ['ATC activity', $mpActive],
        ['Discord', $mpDiscordPill],
        $user->email ? ['Email', '<span class="text-break">' . e($user->email) . '</span>' . $mpCopy($user->email, 'email')] : null,
    ]);
    $mpCreate = array_filter([
        Auth::user()->can('create', \App\Models\Training::class) ? ['Training', 'fa-graduation-cap', route('training.create.id', $user->id)] : null,
        Auth::user()->can('create', \App\Models\Endorsement::class) ? ['Endorsement', 'fa-certificate', route('endorsements.create.id', $user->id)] : null,
        Auth::user()->can('vatssa.terminal.log') ? ['Terminal log entry', 'fa-terminal', route('vatssa.terminal.create', ['cid' => $user->id])] : null,
    ]);
    $mpOpenTrainings = $trainings->filter(fn ($t) => $t->status->isOpen())->count();
@endphp

<div class="card shadow mb-4">
    <div class="card-body pb-3 vt-head">
        <div class="d-flex flex-wrap align-items-start gap-2">
            <div class="who flex-grow-1">{{ $mpName }}
                <button type="button" class="btn btn-link btn-sm p-0 vt-copy align-baseline" data-copy="{{ $mpName }}" title="Copy name"><i class="fas fa-copy"></i></button></div>
            <div class="vt-headbtns">
                <a href="https://stats.vatsim.net/stats/{{ $user->id }}" target="_blank" rel="noopener" class="btn btn-outline-secondary" title="VATSIM stats" aria-label="VATSIM stats"><i class="fas fa-chart-simple"></i></a>
                @can('vatssaQueryUser')
                    <a href="{{ route('vatssa.query-user', ['cid' => $user->id]) }}" class="btn btn-outline-secondary" title="Query user: the public VATSIM record" aria-label="Query user"><i class="fas fa-magnifying-glass"></i></a>
                @endcan
                @if($user->division == 'EUD' && Auth::user()->can('users.manage'))
                    <a href="https://core.vateud.net/manage/controller/{{ $user->id }}/view" target="_blank" rel="noopener" class="btn btn-outline-secondary" title="VATEUD Core profile"><i class="fa-solid fa-earth-europe"></i></a>
                @endif
                @if($mpCreate)
                    <div class="dropdown">
                        <button type="button" class="btn btn-success dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="fas fa-plus"></i><span class="vt-lbl-create"> Create</span></button>
                        <ul class="dropdown-menu dropdown-menu-end shadow">
                            @foreach($mpCreate as [$label, $icon, $href])
                                <li><a class="dropdown-item" href="{{ $href }}"><i class="fas {{ $icon }} me-1"></i> {{ $label }}</a></li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>
        </div>
        <div class="meta">{{ $mpOpenTrainings ? $mpOpenTrainings . ' open ' . ($mpOpenTrainings === 1 ? 'training' : 'trainings') : 'No open training' }} · last login {{ $user->last_login?->diffForHumans() ?? 'never' }}</div>

        <dl class="vt-key">
            @foreach($mpKey as [$label, $value])<div><dt>{!! $label !!}</dt><dd>{!! $value !!}</dd></div>@endforeach
        </dl>

        <details class="vt-details">
            <summary class="vt-details-title">Member details</summary>
            <dl>
                <div><dt>ATC hours by area</dt><dd>
                    @foreach($areas as $area)
                        <div>
                            @if(! Setting::get('atcActivityBasedOnTotalHours'))
                                <i class="far fa-circle-{{ $atcActivityHours[$area->id]['active'] ? 'check text-success' : 'xmark text-danger' }}"></i>
                            @endif
                            {{ $area->name }}: {{ $mpHours($atcActivityHours[$area->id]['hours']) }}h
                            @if($atcActivityHours[$area->id]['graced'])<i class="fas fa-person-praying" data-bs-toggle="tooltip" title="In the grace period for {{ Setting::get('atcActivityGracePeriod', 12) }} months after completing their training"></i>@endif
                        </div>
                    @endforeach
                </dd></div>
                <div><dt>VATSIM hours</dt><dd><div id="vatsim-data"></div></dd></div>
                <div><dt>Last login</dt><dd>{{ $user->last_login?->toEuropeanDateTime() ?? 'Never' }}</dd></div>
                @can('users.manage')
                    <div><dt>Last activity</dt><dd>{{ isset($user->last_activity) ? $user->last_activity->toEuropeanDateTime() : 'N/A' }}</dd></div>
                @endcan
            </dl>
        </details>
    </div>
</div>

<div class="card shadow mb-4 vt-tabbox" id="vtMemberTabs" data-member="{{ $user->id }}">
    <div class="vt-tabnav" role="tablist"></div>
    <div class="vt-tabbody"></div>
</div>

<div class="vt-msrc" hidden>
    <div data-vt-tab="Trainings" data-vt-order="1" data-vt-badge="{{ $mpOpenTrainings ?: '' }}">@include('vatssa.user.sections.trainings')</div>
    <div data-vt-tab="Theory" data-vt-order="2">
        <div class="row g-0">
            <div class="col-xl-6">@include('vatssa.user.theory-card')</div>
            <div class="col-xl-6 border-start">@include('vatssa.user.moodle-card')</div>
        </div>
    </div>
    <div data-vt-tab="Endorsements" data-vt-order="3" data-vt-badge="{{ $endorsements->where('revoked', false)->where('expired', false)->count() ?: '' }}">@include('vatssa.user.sections.endorsements')</div>
    <div data-vt-tab="Activity" data-vt-order="4">
        <div class="row g-0">
            <div class="col-xl-8">@include('vatssa.user.sections.activity')</div>
            <div class="col-xl-4 border-start">@include('vatssa.user.sections.connections')</div>
        </div>
    </div>
    @if($user->teaches->isNotEmpty())
        <div data-vt-tab="Mentoring" data-vt-order="5" data-vt-badge="{{ $user->teaches->count() }}">@include('vatssa.user.sections.mentoring')</div>
    @endif
    @can('viewAccess', $user)
        <div data-vt-tab="Roles" data-vt-order="6">@livewire('user-roles', ['user' => $user])</div>
    @endcan
    @can('vatssaDiscordSync', $user)
        <div data-vt-tab="Discord" data-vt-order="7"><div class="card"><div class="card-body">@include('vatssa.user.discord-sync')</div></div></div>
    @endcan
    @if(Auth::user()->hasPermission('users.manage'))
        <div data-vt-tab="Emails" data-vt-order="8">@include('vatssa.user.theory-and-emails')</div>
    @endif
</div>

<script>
(function () {
    // VATSSA (22 Dec): the member page's sections as tabs, as on the training page. The last tab chosen is remembered.
    var box = document.getElementById('vtMemberTabs');
    if (!box) { return; }
    var nav = box.querySelector('.vt-tabnav'), body = box.querySelector('.vt-tabbody'), key = 'vt.mtab.' + box.dataset.member;
    var items = Array.prototype.slice.call(document.querySelectorAll('.vt-msrc > [data-vt-tab]'))
        .sort(function (a, b) { return Number(a.dataset.vtOrder) - Number(b.dataset.vtOrder); });
    items.forEach(function (el, i) {
        body.appendChild(el);
        var b = document.createElement('button');
        b.type = 'button'; b.setAttribute('role', 'tab'); b.textContent = el.dataset.vtTab;
        if (el.dataset.vtBadge) { var n = document.createElement('i'); n.textContent = el.dataset.vtBadge; b.appendChild(n); }
        b.addEventListener('click', function () { show(i); });
        nav.appendChild(b);
    });
    function show(i) {
        items.forEach(function (el, j) { el.hidden = j !== i; nav.children[j].classList.toggle('active', j === i); nav.children[j].setAttribute('aria-selected', j === i); });
        try { sessionStorage.setItem(key, items[i].dataset.vtTab); } catch (e) {}
        window.dispatchEvent(new Event('resize')); // the activity chart sizes itself when its tab opens
    }
    var start = 0;
    try { var saved = sessionStorage.getItem(key); items.forEach(function (el, j) { if (el.dataset.vtTab === saved) { start = j; } }); } catch (e) {}
    if (items.length) { show(start); } else { box.hidden = true; }
    document.addEventListener('click', function (e) {
        var b = e.target.closest('.vt-copy');
        if (!b) { return; }
        navigator.clipboard.writeText(b.dataset.copy).then(function () { var i = b.querySelector('i'); i.className = 'fas fa-check'; setTimeout(function () { i.className = 'fas fa-copy'; }, 1200); });
    });
})();
</script>
