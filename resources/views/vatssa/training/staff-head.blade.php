{{-- VATSSA: the top of the staff bar. Who the student is, where the training stands (only the chips that matter at this
     stage), every exception set by hand, and "Action needed": the open requests and tasks, handled right here.
     Reads $vt; $relatedTasks is upstream's (old tasks still open show here too). --}}
@php
    use App\Services\VatssaDiscordGate;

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
    <div class="float-end d-flex gap-2 align-items-center">
        @if($vt->can->edit)<a href="{{ route('training.edit', $training->id) }}" class="btn btn-sm btn-outline-secondary" title="Edit type, ratings and details"><i class="fas fa-pencil"></i></a>@endif
        <a href="https://stats.vatsim.net/stats/{{ $training->user_id }}" target="_blank" class="btn btn-sm btn-outline-secondary" title="VATSIM stats"><i class="fas fa-chart-simple"></i></a>
        @include('vatssa.training.request-menu')
    </div>
    <div class="who"><a href="{{ route('user.show', $training->user_id) }}" title="Open the member page">{{ $training->user->name }}</a></div>
    <div class="small mt-1">
        <a href="{{ route('user.show', $training->user_id) }}" class="me-2"><i class="fas fa-user"></i> Member page</a>
        @foreach(array_filter(['CID' => $training->user_id, 'name' => $training->user->name, 'email' => $training->user->email]) as $what => $value)
            <span class="me-2">{{ $value }} <button type="button" class="btn btn-link btn-sm p-0 vt-copy" data-copy="{{ $value }}" title="Copy {{ $what }}"><i class="fas fa-copy"></i></button></span>
        @endforeach
    </div>
    <div class="meta">{{ $training->getInlineRatings() }} · {{ $types[$training->type]['text'] ?? '' }} · {{ $training->area?->name }} · applied {{ $training->created_at->toEuropeanDate() }}</div>

    <div class="vt-chips">
        <span class="vt-pill overridden">{{ $training->status->label() }}</span>
        @if($training->english_only_training)<span class="vt-pill muted">English only</span>@endif
        @if($vt->theoryOpen)<span class="vt-pill {{ $shMeta->theory_state }}"><i class="fas fa-graduation-cap"></i>{{ \App\Models\VatssaTrainingMeta::label($shMeta->theory_state) }}</span>@endif
        @if($vt->inTheory)
            @php [$shMoodleLabel, $shMoodleTone] = $shMeta->moodle_override_by ? ['Waived', 'warn'] : $shMeta->moodleBadge(); @endphp
            <span class="vt-pill {{ $shMoodleTone }}"><i class="fas fa-school"></i>Moodle: {{ $shMoodleLabel }}</span>
        @endif
        @if($shOpen)
            @if($shMeta->discord_override_by)<span class="vt-pill warn"><i class="fab fa-discord"></i>Discord waived</span>
            @elseif($shDiscord === VatssaDiscordGate::IN)<span class="vt-pill passed"><i class="fab fa-discord"></i>On Discord</span>
            @elseif($shDiscord === VatssaDiscordGate::UNKNOWN)<span class="vt-pill muted"><i class="fab fa-discord"></i>Discord not checked yet</span>
            @else<span class="vt-pill danger"><i class="fab fa-discord"></i>{{ $shDiscord === VatssaDiscordGate::LEFT ? 'Left Discord' : 'Not on Discord' }}</span>@endif
            @if(! $shMeta->discord_override_by && $vt->can->override)<button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2 small" data-bs-toggle="modal" data-bs-target="#vtDiscord" title="The student can stay in training without being on the VATSSA Discord"><i class="fab fa-discord"></i> Waive Discord requirement</button>@endif
        @endif
        @if($vt->paused)<span class="vt-pill muted"><i class="fas fa-pause"></i>Paused{{ $shMeta->paused_until ? ' until ' . $shMeta->paused_until->toEuropeanDate() : '' }}</span>@endif
        @if($shPriority)<span class="vt-pill danger"><i class="fas fa-bolt"></i>Priority list since {{ $shMeta->mentor_lost_at->toEuropeanDate() }}</span>@endif
    </div>

    @if($shExceptions)
        <ul class="vt-exc list-unstyled mb-0">
            @foreach($shExceptions as [$icon, $what, $by, $why])
                <li><i class="{{ $icon }} me-1"></i><strong>{{ $what }}</strong>@if($by) by {{ $by }}@endif @if($why)<span class="vt-muted">: {{ $why }}</span>@endif</li>
            @endforeach
        </ul>
    @endif

    @if($vt->openRequests->isNotEmpty() || $shOldTasks->isNotEmpty() || $shInterest)
        <div class="vt-needs mt-3">
            <div class="lbl"><i class="fas fa-hand"></i> Action needed</div>
            @foreach($vt->openRequests as $r)
                <div class="row-item">
                    <i class="fas {{ $r->icon() }}"></i>
                    <div class="flex-grow-1"><strong>{{ $r->label() }}</strong>@if($r->until) <span class="vt-muted">until {{ $r->until->toEuropeanDate() }}</span>@endif
                        <span class="vt-muted">· {{ $r->creator?->name ?? 'Control Center' }}, {{ (int) $r->created_at->diffInDays(now(), true) }} days ago</span>
                        <div class="small">{{ $r->message }}</div></div>
                    @if($vt->can->requests)<button type="button" class="btn btn-sm btn-outline-success" data-bs-toggle="modal" data-bs-target="#vtRqDone{{ $r->id }}">Handle</button>@endif
                </div>
            @endforeach
            @foreach($shOldTasks as $t)
                <div class="row-item"><i class="fas {{ $t->type()->getIcon() }}"></i>
                    <div class="flex-grow-1"><strong>{{ $t->type()->getName() }}</strong> <span class="vt-muted">· old task with {{ $t->assignee?->name }}</span><div class="small">{{ $t->message ?: $t->type()->getText($t) }}</div></div></div>
            @endforeach
            @if($shInterest)
                <div class="row-item"><i class="fas fa-envelope-circle-check"></i>
                    <div class="flex-grow-1"><strong>Activity check sent</strong> <span class="vt-muted">· the student must answer by {{ $shInterest->deadline->toEuropeanDate() }}, or the training closes</span></div></div>
            @endif
        </div>
        @include('vatssa.requests._modals', ['requests' => $vt->openRequests])
    @endif
</div>
<script>
document.addEventListener('click', function (e) {
    var b = e.target.closest('.vt-copy');
    if (!b) { return; }
    navigator.clipboard.writeText(b.dataset.copy).then(function () { var i = b.querySelector('i'); i.className = 'fas fa-check'; setTimeout(function () { i.className = 'fas fa-copy'; }, 1200); });
});
</script>
