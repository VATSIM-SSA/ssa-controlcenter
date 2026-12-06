{{-- VATSSA: the top of the staff bar. Who the student is, where the training stands (only the chips that matter at this
     stage), every exception set by hand, and "Action needed": the open requests and tasks, handled right here.
     Reads $vt; $relatedTasks is upstream's (old tasks still open show here too). --}}
@php
    use App\Services\VatssaDiscordGate;

    // Also the header for mentors and the student (3 Dec), with $shViewer: no exceptions list, no Action needed
    // (they have the Requests card), and nothing only staff should read.
    $shViewer ??= false;
    $shStudent = $shViewer && Auth::id() === $training->user_id;
    // Mentors and the student see the same (Daniël, 4 Dec): email and Discord are how the student is reached, so they
    // are key facts; the dates (applied, theory, queue) fold away. Staff keep the dates open.
    $shMentor = $shViewer;

    $shMeta = $vt->meta->loadMissing('stateBy', 'discordOverrideBy', 'moodleOverrideBy');
    $shOpen = $training->status->isOpen();
    $shDiscord = app(VatssaDiscordGate::class)->status($training->user_id);
    $shPriority = \App\Services\VatssaPipelines::isPriority($training, $shMeta);
    $shExceptions = array_values(array_filter([
        $shMeta->isManual() ? ['fas fa-forward', \App\Models\VatssaTrainingMeta::label($shMeta->theory_state), $shMeta->stateBy?->name, $shMeta->theory_state_reason] : null,
        $shMeta->discord_override_by ? ['fab fa-discord', 'Discord waived', $shMeta->discordOverrideBy?->name, $shMeta->discord_override_reason] : null,
        $shMeta->moodle_override_by ? ['fas fa-school-circle-xmark', 'Moodle waived', $shMeta->moodleOverrideBy?->name, $shMeta->moodle_override_reason] : null,
        (int) $shMeta->attempts_granted > 0 ? ['fas fa-plus', '+' . (int) $shMeta->attempts_granted . ' exam attempts granted', null, null] : null,
    ]));
    $shOldTasks = collect($relatedTasks ?? [])->where('status', \App\Helpers\TaskStatus::PENDING);
    $shInterest = \App\Models\TrainingInterest::where('training_id', $training->id)->whereNull('confirmed_at')->where('expired', \App\Helpers\InterestStatus::NOT_EXPIRED)->where('deadline', '>', now())->latest('id')->first();
@endphp
<div class="card-body pb-3 vt-head">
    {{-- Redesign (3 Dec): name and the state that matters now on top; below it the training's details as a labelled
         grid (as VATUK's Training Place Details), with the dates that tell its story: applied, theory done, on the
         waiting list, mentor, closed. Rows only appear when they apply. --}}
    @php
        $shMentors = $training->mentors->pluck('name')->implode(', ');
        $shWaiting = $shOpen && ! $vt->inTheory && \App\Services\VatssaPipelines::isWaiting($training);
        $shPlace = $shPriority ? \App\Services\VatssaPipelines::priorityPosition($training) : ($shWaiting ? \App\Services\VatssaPipelines::position($training) : null);
        $shDone = in_array($shMeta->theory_state, [\App\Models\VatssaTrainingMeta::PASSED, \App\Models\VatssaTrainingMeta::OVERRIDDEN, \App\Models\VatssaTrainingMeta::NOT_REQUIRED], true);
        $shAgo = fn ($d) => '<span class="vt-muted">· ' . e($d->diffForHumans(['parts' => 1])) . '</span>';
        $shCopy = fn ($v, $what) => ' <button type="button" class="btn btn-link btn-sm p-0 vt-copy" data-copy="' . e($v) . '" title="Copy ' . $what . '"><i class="fas fa-copy"></i></button>';
        // Three levels (Daniël, 3 Dec): the key facts large, then status and area, then the rest small.
        $shKey = array_filter([
            ['CID', (Auth::user()->can('view', $training->user) ? '<a href="' . route('user.show', $training->user_id) . '" class="font-monospace text-reset">' . e($training->user_id) . '</a>' : '<span class="font-monospace">' . e($training->user_id) . '</span>') . $shCopy($training->user_id, 'CID')],
            // The rating being trained and the type together ("S2 Refresh"); the rating the member holds is under the details.
            ['Training', e($training->getInlineRatings()) . ' ' . e($types[$training->type]['text'] ?? '') . ($training->english_only_training ? ' <span class="vt-muted small">· English only</span>' : '')],
            $shPriority ? ['Priority list', ($shPlace ? '#' . $shPlace[0] . ' of ' . $shPlace[1] : 'On the list')] : null,
            ! $shPriority && $shWaiting ? ['Waiting list (' . e($vt->pipeline) . ')', $shPlace ? '#' . $shPlace[0] . ' of ' . $shPlace[1] : 'On the list'] : null,
            $vt->paused ? ['On leave', $shMeta->paused_until ? 'until ' . e($shMeta->paused_until->toEuropeanDate()) : 'Yes'] : null,
            $training->closed_at && ! $shOpen ? ['Closed', e($training->closed_at->toEuropeanDate())] : null,
        ]);
        // The mentor goes last, on the right (Daniël, 4 Dec); each name opens their profile.
        $shWaitedSince = $shPriority ? $shMeta->mentor_lost_at : ($shWaiting ? \App\Services\VatssaPipelines::since($training, $shMeta) : null);
        $shMentorRow = $shOpen && ! $vt->inTheory && $training->mentors->isEmpty() && $shWaitedSince
            ? ['Waited for a mentor', (int) $shWaitedSince->startOfDay()->diffInDays(today(), true) . ' days']
            : ($shOpen && ! $vt->inTheory ? ['Mentor', $training->mentors->isNotEmpty()
            ? $training->mentors->map(fn ($m) => Auth::user()->can('view', $m) // a link only where the profile may be opened (4 Dec)
                ? '<a href="' . route('user.show', $m->id) . '" class="text-reset">' . e($m->name) . '</a>' : e($m->name))->implode(', ')
            : '<span class="vt-muted">' . ($shPriority && ! $shStudent ? 'Needs one' : ($vt->paused ? 'None during the leave' : 'None yet')) . '</span>'] : null);
        $shMore = array_filter([
            $training->user->email ? ['Email', '<span class="text-break">' . e($training->user->email) . '</span>' . $shCopy($training->user->email, 'email')] : null,
            ['Current rating', e(\App\Services\VatssaTrainingRules::current($training->user)->name)],
            ['Applied', e($training->created_at->toEuropeanDate()) . ' ' . $shAgo($training->created_at)],
            \App\Services\VatssaTheoryStage::on() ? ['Theory', '<span class="vt-pill ' . e($shMeta->theory_state) . '"><i class="fas fa-graduation-cap"></i>' . e(\App\Models\VatssaTrainingMeta::label($shMeta->theory_state)) . '</span>'
                . ($shDone && $shMeta->theory_state_at ? ' ' . e($shMeta->theory_state_at->toEuropeanDate()) : '')] : null,
            $vt->inTheory ? ['Moodle', (function () use ($shMeta) { [$l, $t] = $shMeta->moodle_override_by ? ['Waived', 'warn'] : $shMeta->moodleBadge(); return '<span class="vt-pill ' . e($t) . '"><i class="fas fa-school"></i>' . e($l) . '</span>'; })()] : null,
            $shPriority ? ['On the priority list since', e($shMeta->mentor_lost_at->toEuropeanDate()) . ($shMeta->priority_reason && ! $shStudent ? ' <span class="vt-muted">· ' . e($shMeta->priority_reason) . '</span>' : '')] : null,
            ! $shPriority && $shWaiting ? ['On the waiting list since', e(\App\Services\VatssaPipelines::since($training, $shMeta)->toEuropeanDate())] : null,
            ! $shPriority && ! $shWaiting && ! $vt->inTheory && $shMeta->queue_date ? ['Queue date', e($shMeta->queue_date->toEuropeanDate())] : null,
            $training->started_at && (\App\Services\VatssaPipelines::inTraining($training) || ! $shOpen) ? ['Training started', e($training->started_at->toEuropeanDate())] : null,
            $vt->paused && $shMeta->pause_reason ? ['Leave reason', e(\Illuminate\Support\Str::limit($shMeta->pause_reason, 80))] : null,
            $training->closed_at && ! $shOpen && $training->closed_reason ? ['Closed because', e($training->closed_reason)] : null,
            $shOpen ? ['Discord', ($shMeta->discord_override_by ? '<span class="vt-pill warn"><i class="fab fa-discord"></i>Waived</span>'
                : ($shDiscord === VatssaDiscordGate::IN ? '<span class="vt-pill passed"><i class="fab fa-discord"></i>On Discord</span>'
                : ($shDiscord === VatssaDiscordGate::UNKNOWN ? '<span class="vt-pill muted"><i class="fab fa-discord"></i>Not checked yet</span>'
                : '<span class="vt-pill danger"><i class="fab fa-discord"></i>' . ($shDiscord === VatssaDiscordGate::LEFT ? 'Left Discord' : 'Not on Discord') . '</span>')))
                ] : null, // waiving it is in More actions (4 Dec)
            // Every training that has, or ever had, a mentor, and every student with any no-show on record (Daniël, 6 Dec).
            ($training->mentors->isNotEmpty() || $vt->noShows->isNotEmpty() || $vt->earlierNoShows->isNotEmpty()
                || $training->activities()->where('type', 'MENTOR')->whereNotNull('new_data')->exists())
                ? ['No-shows', (function () use ($vt) { $n = $vt->noShows->whereNull('removed_at')->count(); $e = $vt->earlierNoShows->whereNull('removed_at')->count();
                    return '<span class="vt-pill ' . \App\Models\VatssaNoShow::tone($n) . '"><i class="fas fa-user-xmark"></i>' . $n . ' of ' . \App\Models\VatssaNoShow::LIMIT . '</span>'
                        . ($e > 0 ? ' <span class="vt-pill muted" title="On earlier trainings of this student">+' . $e . ' earlier</span>' : '')
                        . ($n + $e > 0 || $vt->noShows->isNotEmpty() ? ' <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-bs-toggle="modal" data-bs-target="#vtNoShows">Details</button>' : ''); })()]
                : null,
        ]);
    @endphp
    {{-- Level 1: who, and the Request button. --}}
    <div class="d-flex flex-wrap align-items-start gap-2">
        <div class="who flex-grow-1"><a href="{{ route('user.show', $training->user_id) }}" title="Open the member page">{{ $training->user->name }}</a>
            <button type="button" class="btn btn-link btn-sm p-0 vt-copy align-baseline" data-copy="{{ $training->user->name }}" title="Copy name"><i class="fas fa-copy"></i></button></div>
    @php
        // The Create menu of Training reports, as a shortcut (4 Dec): reports, exam reports and one-time links.
        $shCreate = array_filter([
            ! $vt->inTheory && $training->status->isInProgress() && Auth::user()->can('create', [\App\Models\TrainingReport::class, $training])
                ? ['Training report', 'fa-file-pen', 'href', route('training.report.create', ['training' => $training->id])] : null,
            $training->status === \App\Helpers\TrainingStatus::AWAITING_EXAM && Auth::user()->can('create', [\App\Models\TrainingExamination::class, $training])
                ? ['Exam report', 'fa-file-circle-check', 'href', route('training.examination.create', ['training' => $training->id])] : null,
            Auth::user()->can('create', [\App\Models\OneTimeLink::class, $training, \App\Models\OneTimeLink::TRAINING_REPORT_TYPE])
                ? ['Report one-time link', 'fa-link', 'click', '#getOneTimeLinkReport'] : null,
            Auth::user()->can('create', [\App\Models\OneTimeLink::class, $training, \App\Models\OneTimeLink::TRAINING_EXAMINATION_TYPE])
                ? ['Examination one-time link', 'fa-link', 'click', '#getOneTimeLinkExam'] : null,
        ]);
        $shCanReport = $shCreate !== [];
        // Mentors and the student have it here; staff have it in the Actions card (4 Dec).
        $shCanComment = $shViewer && Auth::user()->can('comment', [\App\Models\TrainingActivity::class, $training]);
    @endphp
        {{-- One row of buttons, all the same size (4 Dec): profile and stats, Add comment, Create, then the actions menu. --}}
        <div class="vt-headbtns">
            <a href="{{ route('user.show', $training->user_id) }}" class="btn btn-outline-secondary" title="Member page" aria-label="Member page"><i class="fas fa-user"></i></a>
            <a href="https://stats.vatsim.net/stats/{{ $training->user_id }}" target="_blank" class="btn btn-outline-secondary" title="VATSIM stats" aria-label="VATSIM stats"><i class="fas fa-chart-simple"></i></a>
            @if($shCanComment)<button type="button" class="btn btn-outline-success" data-vt-comment title="Add comment"><i class="fas fa-comment"></i><span class="vt-lbl-create"> Add comment</span></button>@endif
            @if($shCanReport)
                <div class="dropdown">
                    <button type="button" class="btn btn-success dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="fas fa-plus"></i><span class="vt-lbl-create"> Create</span></button>
                    <ul class="dropdown-menu dropdown-menu-end shadow">
                        @foreach($shCreate as [$label, $icon, $kind, $target])
                            <li>@if($kind === 'href')<a class="dropdown-item" href="{{ $target }}"><i class="fas {{ $icon }} me-1"></i> {{ $label }}</a>
                                @else<button type="button" class="dropdown-item" data-vt-click="{{ $target }}"><i class="fas {{ $icon }} me-1"></i> {{ $label }}</button>@endif</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            @include('vatssa.training.request-menu')
        </div>
    </div>
    {{-- Level 2: status and area. --}}
    <div class="vt-sub">
        @unless($shPriority)<span class="vt-pill overridden">{{ $training->status->label() }}</span>@endunless {{-- the Priority list pill says it (4 Dec) --}}
        @if($vt->paused)<span class="vt-pill muted"><i class="fas fa-pause"></i>Paused</span>@endif
        @if($shPriority)<span class="vt-pill danger"><i class="fas fa-bolt"></i>Priority list</span>@endif
        <span class="area"><i class="fas fa-location-dot"></i> {{ $training->area?->name }}</span>
    </div>
    @if(true) {{-- everyone: email and Discord are key facts --}}
        @php
            $shContact = ['Email', 'Discord', 'No-shows']; // no-shows next to Discord (6 Dec)
            // CID and Training, then how to reach the student, then the list place, leave or closing; the mentor last.
            $shKey = array_merge(array_slice(array_values($shKey), 0, 2), array_values(array_filter($shMore, fn ($row) => in_array($row[0], $shContact, true))), array_slice(array_values($shKey), 2));
            $shMore = array_values(array_filter($shMore, fn ($row) => ! in_array($row[0], $shContact, true)));
        @endphp
    @endif
    @php if ($shMentorRow) { $shKey[] = $shMentorRow; } @endphp
    {{-- Level 1: the key facts. --}}
    <dl class="vt-key">
        @foreach($shKey as [$label, $value])<div><dt>{!! $label !!}</dt><dd>{!! $value !!}</dd></div>@endforeach
    </dl>
    {{-- Level 3: the rest, small, always folded (4 Dec); exceptions set by hand are in here too. --}}
    <details class="vt-details">
        <summary class="vt-details-title">Training details @if($shExceptions && ! $shStudent)<span class="vt-pill warn ms-1">{{ count($shExceptions) }} set by hand</span> @endif</summary>
        <dl>@foreach($shMore as [$label, $value])<div><dt>{!! $label !!}</dt><dd>{!! $value !!}</dd></div>@endforeach</dl>
    @if($shExceptions && ! $shStudent)
        <ul class="vt-exc list-unstyled mb-0 mt-3">
            @foreach($shExceptions as [$icon, $what, $by, $why])
                <li><i class="{{ $icon }} me-1"></i><strong>{{ $what }}</strong>@if($by) by {{ $by }}@endif @if($why)<span class="vt-muted">: {{ $why }}</span>@endif</li>
            @endforeach
        </ul>
    @endif
    </details>

</div>
<script>
document.addEventListener('click', function (e) {
    var b = e.target.closest('.vt-copy');
    if (!b) { return; }
    navigator.clipboard.writeText(b.dataset.copy).then(function () { var i = b.querySelector('i'); i.className = 'fas fa-check'; setTimeout(function () { i.className = 'fas fa-copy'; }, 1200); });
});
</script>
