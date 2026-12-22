{{-- VATSSA (22 Dec): the member page in the training page's layout. A header with who the member is and the facts that
     matter, the buttons on the right; an Activity section (controlling: the key figures, the details folded, the chart
     and recent connections); then one box with a tab per section. Included from user/show.blade.php while the theory
     stage is on; the sections are the same partials the old layout uses. The scripts at the end of user/show (VATSIM
     hours into #vatsim-data, the activity chart, endorsement dates) still run. --}}
@include('vatssa.theory._style')
@php
    use App\Models\VatssaGroup;
    use App\Models\VatssaGroupMember;
    use App\Services\VatssaDiscordGate;

    $mpViewer = Auth::user();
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
        : '<span class="vt-pill ' . ($user->isAtcActive() ? 'passed' : 'danger') . '"><i class="fas fa-circle-' . ($user->isAtcActive() ? 'check' : 'xmark') . '"></i>' . ($user->isAtcActive() ? 'Active' : 'Inactive') . '</span>';
    $mpLogin = $user->last_login ? e($user->last_login->diffForHumans(['parts' => 1])) . ' <span class="vt-muted small">· ' . e($user->last_login->toEuropeanDate()) . '</span>' : '<span class="vt-muted">Never</span>';
    $mpKey = array_filter([
        ['CID', '<span class="font-monospace">' . e($user->id) . '</span>' . $mpCopy($user->id, 'CID')],
        ['Rating', e($user->rating_short)],
        [config('app.mode') == 'subdivision' ? 'Sub/Division' : 'Division', e(config('app.mode') == 'subdivision' ? $user->division . ' / ' . $user->subdivision : $user->division)],
        ['Discord', $mpDiscordPill],
        $user->email ? ['Email', '<span class="text-break">' . e($user->email) . '</span>' . $mpCopy($user->email, 'email')] : null,
    ]);

    // Groups: those the member is in that the viewer may see, and those the viewer may add them to (22 Dec).
    $mpSeesGroups = VatssaGroup::isStaff($mpViewer) || VatssaGroup::anyManagedBy($mpViewer);
    $mpGroups = $mpSeesGroups
        ? VatssaGroupMember::where('user_id', $user->id)->whereNull('removed_at')->whereIn('group_id', VatssaGroup::visibleTo($mpViewer)->select('id'))
            ->with('group')->get()->filter(fn ($m) => $m->group)->sortBy(fn ($m) => $m->group->name)->values()
        : collect();
    $mpAddable = $mpSeesGroups
        ? VatssaGroup::visibleTo($mpViewer)->whereNull('archived_at')->orderBy('name')->get()
            ->filter(fn ($g) => $g->membersEditableBy($mpViewer) && ! $mpGroups->contains('group_id', $g->id))->values()
        : collect();

    $mpTerminal = $mpViewer->can('vatssa.terminal.view')
        ? \App\Models\VatssaTerminalQuery::where('cid', $user->id)->with(['actions', 'opener'])->orderByDesc('opened_at')->get()
        : null;

    // Feedback the member gave and got, as far as the viewer may read feedback (the feedback report's own rules).
    $mpFeedback = $mpViewer->can('viewFeedback', \App\Models\ManagementReport::class)
        ? \App\Models\Feedback::visibleTo($mpViewer)->where(fn ($q) => $q->where('submitter_user_id', $user->id)->orWhere('reference_user_id', $user->id))
            ->with(['submitter', 'referenceUser', 'referencePosition'])->latest()->limit(100)->get()
        : null;

    $mpCreate = array_filter([
        $mpViewer->can('create', \App\Models\Training::class) ? ['Training', 'fa-graduation-cap', route('training.create.id', $user->id), null] : null,
        $mpViewer->can('create', \App\Models\Endorsement::class) ? ['Endorsement', 'fa-certificate', route('endorsements.create.id', $user->id), null] : null,
        $mpAddable->isNotEmpty() ? ['Add to a group', 'fa-user-plus', null, '#vtAddToGroup'] : null,
        $mpViewer->can('vatssa.terminal.log') ? ['Terminal log entry', 'fa-terminal', route('vatssa.terminal.create', ['cid' => $user->id]), null] : null,
    ]);
    $mpOpenTrainings = $trainings->filter(fn ($t) => $t->status->isOpen())->count();
@endphp
<style>
    .vt-act { display: flex; flex-wrap: wrap; gap: .75rem 3rem; padding: 1rem 1.25rem .75rem; }
    .vt-act .lbl, .vt-act-more dt, .vt-twin-title { font-size: .72rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase; color: var(--bs-secondary-color); }
    .vt-act .v { font-size: 1.15rem; font-weight: 600; color: var(--bs-emphasis-color); margin-top: .15rem; }
    .vt-act-more { border-top: 1px solid var(--bs-border-color); padding: .6rem 1.25rem; margin: 0 !important; }
    .vt-act-more[open] { padding-bottom: 1.25rem; }
    .vt-act-more dl { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 1rem 2rem; margin: .9rem 0 0; font-size: .9rem; }
    .vt-act-more dd { margin: .3rem 0 0; line-height: 1.6; }
    .vt-act-split { display: grid; grid-template-columns: 2fr 1fr; gap: 1rem; margin-top: 1.25rem; }
    .vt-act-split .card { box-shadow: none !important; margin-bottom: 0 !important; border: 1px solid var(--bs-border-color) !important; border-radius: .5rem; }
    .vt-act-split .card-header { background: transparent !important; border-bottom: 1px solid var(--bs-border-color); padding: .6rem 1rem !important; }
    .vt-act-split .card-header h6 { color: var(--bs-emphasis-color) !important; font-size: .85rem; }
    .vt-act-chart .card-header { display: none !important; } /* the section is already called Activity */
    .vt-twin { display: grid; grid-template-columns: 1fr 1fr; }
    .vt-twin > section { padding: 1rem 1.25rem; min-width: 0; }
    .vt-twin > section + section { border-left: 1px solid var(--bs-border-color); }
    .vt-twin-title { margin: 0 0 .75rem; }
    .vt-twin .card { box-shadow: none !important; border: 0 !important; margin: 0 !important; background: transparent; }
    .vt-twin .card-header { background: transparent !important; border: 0 !important; padding: 0 0 .5rem !important; }
    .vt-twin .card-header h6 { display: none; } /* the section title says it; the theory state pill stays */
    .vt-twin .card-body { padding: 0 !important; }
    .vt-twin .list-group-item { background: transparent; padding-left: 0; padding-right: 0; }
    .vt-feedback { white-space: pre-line; min-width: 18rem; }
    /* Moodle: label and value side by side instead of stacked blocks (22 Dec). */
    .vt-twin > section:last-child .card-body { display: grid; grid-template-columns: 8.5rem minmax(0, 1fr); gap: .45rem 1rem; align-items: baseline; }
    .vt-twin > section:last-child .vt-section-title { margin: 0; font-size: .72rem; letter-spacing: .06em; }
    .vt-twin > section:last-child .card-body > p, .vt-twin > section:last-child .card-body > ul { margin: 0 !important; }
    /* Buttons in the tabs' own headers: btn-light disappears on a light page (22 Dec). */
    #vtMemberTabs .vt-tabbody .btn-light { background: transparent; color: var(--bs-emphasis-color); border: 1px solid var(--bs-border-color); }
    #vtMemberTabs .vt-tabbody .btn-light:hover { background: #0197b0; color: #fff; border-color: #0197b0; }
    #vtMemberTabs .vt-tabbody .card-header h6 { color: var(--bs-emphasis-color) !important; }
    #vtMemberTabs .vt-tabnav button i { background: #fff; color: #0b3d45; } /* counts, not warnings (22 Dec) */
    /* Phones: the tabs as a tidy three-column grid, every one in sight; figures and boxes stack (22 Dec). */
    @media (max-width: 768px) {
        #vtMemberTabs .vt-tabnav { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .35rem; padding: .6rem; }
        #vtMemberTabs .vt-tabnav button { justify-content: center; padding: .45rem .3rem; border-radius: .45rem; font-size: .82rem; background: rgba(255,255,255,.12); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        #vtMemberTabs .vt-tabnav button.active { background: var(--bs-body-bg); }
        .vt-head .vt-key { justify-content: flex-start; gap: .75rem 1.5rem; }
        .vt-head .vt-key > div { min-width: calc(50% - .75rem); }
        .vt-head .vt-headbtns { width: 100%; justify-content: flex-start; }
        .vt-act-more dl, .vt-act-split, .vt-twin { grid-template-columns: 1fr; }
        .vt-twin > section + section { border-left: 0; border-top: 1px solid var(--bs-border-color); }
    }
</style>

<div class="card shadow mb-4">
    <div class="card-body pb-3 vt-head">
        <div class="d-flex flex-wrap align-items-start gap-2">
            <div class="who flex-grow-1">{{ $mpName }}
                <button type="button" class="btn btn-link btn-sm p-0 vt-copy align-baseline" data-copy="{{ $mpName }}" title="Copy name"><i class="fas fa-copy"></i></button></div>
            <div class="vt-headbtns">
                @can('vatssaQueryUser')
                    <form method="POST" action="{{ route('vatssa.user.refresh', $user->id) }}" class="d-inline">@csrf
                        <button type="submit" class="btn btn-outline-secondary" title="Update now: VATSIM, ATC hours, Discord roles and Moodle" aria-label="Update now"><i class="fas fa-rotate"></i></button>
                    </form>
                @endcan
                <a href="https://stats.vatsim.net/stats/{{ $user->id }}" target="_blank" rel="noopener" class="btn btn-outline-secondary" title="VATSIM stats" aria-label="VATSIM stats"><i class="fas fa-chart-simple"></i></a>
                @can('vatssaQueryUser')
                    <a href="{{ route('vatssa.query-user', ['cid' => $user->id]) }}" class="btn btn-outline-secondary" title="Query user: the public VATSIM record" aria-label="Query user"><i class="fas fa-magnifying-glass"></i></a>
                @endcan
                @if($user->division == 'EUD' && $mpViewer->can('users.manage'))
                    <a href="https://core.vateud.net/manage/controller/{{ $user->id }}/view" target="_blank" rel="noopener" class="btn btn-outline-secondary" title="VATEUD Core profile"><i class="fa-solid fa-earth-europe"></i></a>
                @endif
                @if($mpCreate)
                    <div class="dropdown">
                        <button type="button" class="btn btn-success dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="fas fa-plus"></i><span class="vt-lbl-create"> Create</span></button>
                        <ul class="dropdown-menu dropdown-menu-end shadow">
                            @foreach($mpCreate as [$label, $icon, $href, $modal])
                                <li>@if($href)<a class="dropdown-item" href="{{ $href }}"><i class="fas {{ $icon }} me-1"></i> {{ $label }}</a>
                                    @else<button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="{{ $modal }}"><i class="fas {{ $icon }} me-1"></i> {{ $label }}</button>@endif</li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>
        </div>
        <div class="meta">{{ $mpOpenTrainings ? $mpOpenTrainings . ' open ' . ($mpOpenTrainings === 1 ? 'training' : 'trainings') : 'No open training' }}
            · last login <span title="{{ $user->last_login?->toEuropeanDateTime() }}">{{ $user->last_login?->diffForHumans(['parts' => 1]) ?? 'never' }}</span>
            @can('users.manage')· last active in CC <span title="{{ $user->last_activity?->toEuropeanDateTime() }}">{{ $user->last_activity?->diffForHumans(['parts' => 1]) ?? 'never' }}</span>@endcan</div>

        <dl class="vt-key">
            @foreach($mpKey as [$label, $value])<div><dt>{!! $label !!}</dt><dd>{!! $value !!}</dd></div>@endforeach
        </dl>
    </div>
</div>

<x-vatssa.card title="Activity" icon="fa-tower-broadcast">
    <div class="vt-act">
        <div><div class="lbl">ATC activity</div><div class="v">{!! $mpActive !!}</div></div>
        <div><div class="lbl">Hours as {{ $user->rating_short }}</div><div class="v"><span id="vtRatingHours" data-rating="{{ strtolower($user->rating_short) }}">…</span></div></div>
    </div>
    <details class="vt-details vt-act-more">
        <summary class="vt-details-title">Details</summary>
        <dl>
            <div><dt>Activity hours by area</dt><dd>
                @foreach($areas as $area)
                    <div>
                        @if(! Setting::get('atcActivityBasedOnTotalHours'))
                            <i class="far fa-circle-{{ $atcActivityHours[$area->id]['active'] ? 'check text-success' : 'xmark text-danger' }}"></i>
                        @endif
                        {{ $area->name }}: {{ $mpHours($atcActivityHours[$area->id]['hours']) }}h
                        @if($atcActivityHours[$area->id]['graced'])<i class="fas fa-person-praying" data-bs-toggle="tooltip" title="In the grace period for {{ Setting::get('atcActivityGracePeriod', 12) }} months after completing their training"></i>@endif
                    </div>
                @endforeach
                <div class="vt-muted mt-1">Total {{ $mpHours($totalHours) }}h</div>
            </dd></div>
            <div><dt>VATSIM hours by rating</dt><dd><div id="vatsim-data"></div></dd></div>
            <div><dt>Recent sessions</dt><dd>{{ $recentAtcSessions->count() }}</dd></div>
        </dl>
        <div class="vt-act-split">
            <div class="vt-act-chart">@include('vatssa.user.sections.activity')</div>
            <div class="vt-act-conn">@include('vatssa.user.sections.connections')</div>
        </div>
    </details>
</x-vatssa.card>

<div class="card shadow mb-4 vt-tabbox" id="vtMemberTabs" data-member="{{ $user->id }}">
    <div class="vt-tabnav" role="tablist"></div>
    <div class="vt-tabbody"></div>
</div>

<div class="vt-msrc" hidden>
    <div data-vt-tab="Trainings" data-vt-order="2" data-vt-badge="{{ $mpOpenTrainings ?: '' }}">@include('vatssa.user.sections.trainings')</div>
    <div data-vt-tab="Theory" data-vt-order="3">
        <div class="vt-twin">
            <section><h6 class="vt-twin-title"><i class="fas fa-graduation-cap me-1"></i> Theory exams</h6>@include('vatssa.user.theory-card')</section>
            <section><h6 class="vt-twin-title"><i class="fas fa-school me-1"></i> Moodle</h6>@include('vatssa.user.moodle-card')</section>
        </div>
    </div>
    <div data-vt-tab="Endorsements" data-vt-order="4" data-vt-badge="{{ $endorsements->where('revoked', false)->where('expired', false)->count() ?: '' }}">@include('vatssa.user.sections.endorsements')</div>
    @if($mpSeesGroups)
        <div data-vt-tab="Groups" data-vt-order="5" data-vt-badge="{{ $mpGroups->count() ?: '' }}">
            <div class="card">
                <div class="card-header py-3 d-flex flex-row align-items-center justify-content-between">
                    <h6 class="m-0 fw-bold">Groups</h6>
                    @if($mpAddable->isNotEmpty())<button type="button" class="btn btn-icon btn-light" data-bs-toggle="modal" data-bs-target="#vtAddToGroup"><i class="fas fa-user-plus"></i> Add to a group</button>@endif
                </div>
                <div class="card-body {{ $mpGroups->isEmpty() ? '' : 'p-0' }}">
                    @if($mpGroups->isEmpty())
                        <p class="mb-0">Not in any group you can see.</p>
                    @else
                        <table class="table table-sm table-hover table-leftpadded mb-0">
                            <thead class="table-light"><tr><th>Group</th><th>In it since</th><th>Added by</th></tr></thead>
                            <tbody>
                            @foreach($mpGroups as $m)
                                <tr>
                                    <td><a href="{{ route('vatssa.groups.show', $m->group) }}">{{ $m->group->name }}</a>@if($m->group->isArchived()) <span class="vt-pill muted ms-1">Archived</span>@endif</td>
                                    <td>{{ $m->created_at?->toEuropeanDate() }}</td>
                                    <td>{{ $m->added_by ? (\App\Models\User::find($m->added_by)?->name ?? 'CID ' . $m->added_by) : '–' }}</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    @endif
                </div>
            </div>
        </div>
    @endif
    @if($mpTerminal !== null)
        <div data-vt-tab="Terminal log" data-vt-order="7" data-vt-badge="{{ $mpTerminal->count() ?: '' }}">
            <div class="card">
                <div class="card-header py-3 d-flex flex-row align-items-center justify-content-between">
                    <h6 class="m-0 fw-bold">Terminal log</h6>
                    @can('vatssa.terminal.log')<a class="btn btn-icon btn-light" href="{{ route('vatssa.terminal.create', ['cid' => $user->id]) }}"><i class="fas fa-plus"></i> Log a profile opened</a>@endcan
                </div>
                <div class="card-body {{ $mpTerminal->isEmpty() ? '' : 'p-0' }}">
                    @if($mpTerminal->isEmpty())
                        <p class="mb-0">Never opened in the terminal.</p>
                    @else
                        <table class="table table-sm table-hover table-leftpadded mb-0">
                            <thead class="table-light"><tr><th>Opened</th><th>Why</th><th>Further actions</th><th>By</th></tr></thead>
                            <tbody>
                            @foreach($mpTerminal as $query)
                                <tr><td class="text-nowrap"><a href="{{ route('vatssa.terminal.show', $query) }}">{{ $query->opened_at->toEuropeanDate() }}</a></td>
                                    <td>@include('vatssa.terminal._reason')</td><td>@include('vatssa.terminal._actions')</td>
                                    <td>{{ $query->opener?->name ?? '–' }}</td></tr>
                            @endforeach
                            </tbody>
                        </table>
                    @endif
                </div>
            </div>
        </div>
    @endif
    @if($mpFeedback !== null)
        <div data-vt-tab="Feedback" data-vt-order="7.5" data-vt-badge="{{ $mpFeedback->count() ?: '' }}">
            <div class="card">
                <div class="card-body {{ $mpFeedback->isEmpty() ? '' : 'p-0' }}">
                    @if($mpFeedback->isEmpty())
                        <p class="mb-0">No feedback given or received.</p>
                    @else
                        <div class="table-responsive"><table class="table table-sm table-hover table-leftpadded mb-0">
                            <thead class="table-light"><tr><th>Date</th><th></th><th>From / about</th><th>Position</th><th>Feedback</th></tr></thead>
                            <tbody>
                            @foreach($mpFeedback as $f)
                                @php $received = (int) $f->reference_user_id === (int) $user->id; @endphp
                                <tr>
                                    <td class="text-nowrap">{{ $f->created_at?->toEuropeanDate() }}</td>
                                    <td><span class="vt-pill {{ $received ? 'passed' : 'muted' }}">{{ $received ? 'Received' : 'Given' }}</span></td>
                                    <td class="text-nowrap">@php $other = $received ? $f->submitter : $f->referenceUser; @endphp
                                        @if($other)<a href="{{ route('user.show', $other->id) }}">{{ $other->name }}</a>@else<span class="vt-muted">–</span>@endif</td>
                                    <td class="text-nowrap">{{ $f->referencePosition?->callsign ?? '–' }}</td>
                                    <td class="vt-feedback">{{ $f->feedback }}</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table></div>
                    @endif
                </div>
            </div>
        </div>
    @endif
    @if($user->teaches->isNotEmpty())
        <div data-vt-tab="Mentoring" data-vt-order="1" data-vt-badge="{{ $user->teaches->count() }}">@include('vatssa.user.sections.mentoring')</div>
    @endif
    @can('viewAccess', $user)
        <div data-vt-tab="Roles" data-vt-order="6">@livewire('user-roles', ['user' => $user])</div>
    @endcan
    @can('vatssaDiscordSync', $user)
        <div data-vt-tab="Discord" data-vt-order="8"><div class="card"><div class="card-body">@include('vatssa.user.discord-sync')</div></div></div>
    @endcan
    @if($mpViewer->hasPermission('users.manage'))
        <div data-vt-tab="Emails" data-vt-order="9">@include('vatssa.user.theory-and-emails')</div>
    @endif
</div>

@if($mpAddable->isNotEmpty())
    {{-- Add to a group (22 Dec): the same add the group page uses, for this one CID; the page comes back here. --}}
    <x-vatssa.action-modal id="vtAddToGroup" icon="fa-user-plus" tone="#1f9d55" title="Add to a group" submit="Add to group" submitClass="btn-success"
        :action="route('vatssa.groups.members.add', $mpAddable->first())"
        :description="'Adds ' . $mpName . ' (' . $user->id . ') to the group you choose. Only groups you manage are listed.'">
        <input type="hidden" name="cids" value="{{ $user->id }}">
        <label class="form-label fw-semibold" for="vtGroupPick">Group</label>
        <select class="form-select" id="vtGroupPick" required>
            @foreach($mpAddable as $g)<option value="{{ route('vatssa.groups.members.add', $g) }}">{{ $g->name }}</option>@endforeach
        </select>
    </x-vatssa.action-modal>
    <script>
    (function () {
        var pick = document.getElementById('vtGroupPick');
        if (!pick) { return; }
        var form = pick.closest('form');
        var sync = function () { form.action = pick.value; };
        pick.addEventListener('change', sync);
        sync();
    })();
    </script>
@endif

<script>
(function () {
    // Hours on the current rating, from VATSIM (the same lookup the details use).
    var el = document.getElementById('vtRatingHours');
    if (!el) { return; }
    fetch("{{ route('user.vatsimhours') }}?cid={{ $user->id }}").then(function (r) { return r.json(); }).then(function (d) {
        var h = d && d.data ? d.data[el.dataset.rating] : null;
        el.textContent = h != null ? Math.round(h) + ' h' : 'No data';
    }).catch(function () { el.textContent = 'No data'; });
})();
</script>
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
