{{-- VATSSA: the member's Moodle account, the courses it is enrolled in (live from Moodle, cached for 5 minutes),
     and every exception that applies: waivers on the current training, a manual theory state, passes by override.
     Staff and mentors only: it holds staff notes, and each view asks Moodle. The member has My training.
     Anyone with a staff role sees it on their own page too (Daniël, 22 Dec). --}}
@if(! Auth::user()->is($user) || Auth::user()->can('vatssaQueryUser'))
@php
    $mcClient = app(\App\Services\VatssaMoodleClient::class);
    $mcLink = \Illuminate\Support\Facades\DB::table('vatssa_moodle_links')->where('user_id', $user->id)->first();
    $mcExams = \App\Models\VatssaTheoryExam::with('rating')->get()->keyBy('moodle_course_id');
    $mcTraining = \App\Models\Training::where('user_id', $user->id)->where('status', '>=', 0)->latest('id')->first();
    $mcMeta = $mcTraining ? \App\Models\VatssaTrainingMeta::peek($mcTraining) : null;
    $mcPasses = \App\Models\VatssaTheoryResult::where('user_id', $user->id)->where('source', 'override')->with('rating', 'overrideBy')->get();

    $mcError = null; $mcMoodleId = null; $mcCourses = null;
    if (! $mcClient->configured()) {
        $mcError = 'Moodle is not connected to CC.';
    } elseif (\Illuminate\Support\Facades\Cache::has('vatssa-moodle-down')) {
        // Moodle failed in the last minute: do not make every member page wait for it again.
        $mcError = 'Moodle could not be reached just now.';
    } else {
        try {
            [$mcMoodleId, $mcCourses] = \Illuminate\Support\Facades\Cache::remember('vatssa-moodle-member-' . $user->id, 300, function () use ($mcClient, $user) {
                $id = $mcClient->userIdFor($user->id);

                return [$id, $id ? $mcClient->userCourses($id) : []];
            });
        } catch (\Throwable $e) {
            // Any failure, not only the client's own (Sourcery, PR 74): the rest of the member page must still show.
            report($e);
            \Illuminate\Support\Facades\Cache::put('vatssa-moodle-down', true, 60);
            $mcError = 'Moodle could not be reached just now.';
        }
    }
    $mcNames = \App\Models\User::whereIn('id', array_filter([$mcLink?->linked_by, $mcMeta?->theory_state_by, $mcMeta?->discord_override_by, $mcMeta?->moodle_override_by]))->get()->keyBy('id');
    $mcUserName = fn ($id) => $id ? ($mcNames->get($id)?->name ?? 'CID ' . $id) : 'unknown';
@endphp
<div class="card shadow mb-4">
    <div class="card-header bg-primary py-3 d-flex flex-row align-items-center justify-content-between">
        <h6 class="m-0 fw-bold text-white"><i class="fas fa-school me-1"></i> Moodle</h6>
        @if($mcMoodleId)<span class="vt-pill passed" style="background: var(--bs-body-bg)"><i class="fas fa-link"></i>Account found</span>
        @elseif(! $mcError)<span class="vt-pill warn" style="background: var(--bs-body-bg)">No account yet</span>@endif
    </div>
    <div class="card-body">
        <div class="vt-section-title">Account</div>
        <p class="small mb-3">
            @if($mcLink)
                Linked by hand to Moodle user {{ $mcLink->moodle_user_id }} by {{ $mcUserName($mcLink->linked_by) }}, {{ \Illuminate\Support\Carbon::parse($mcLink->created_at)->toEuropeanDate() }}.
            @elseif($mcMoodleId)
                Moodle user {{ $mcMoodleId }}, found by username {{ $user->id }}.
            @elseif($mcError)
                <span class="vt-muted">{{ $mcError }}</span>
            @else
                No Moodle account with username {{ $user->id }}. They need to log in to the training platform once.
            @endif
            @if($mcMeta && $mcMeta->moodle_sync_state === 'failed')<br><span class="text-danger">Sync failing: {{ $mcMeta->moodle_sync_error }}</span>@endif
        </p>

        <div class="vt-section-title">Enrolled courses</div>
        @if($mcCourses === null)
            <p class="small vt-muted mb-3">Shown when Moodle can be reached.</p>
        @elseif($mcCourses === [])
            <p class="small vt-muted mb-3">None.</p>
        @else
            <ul class="list-unstyled small mb-3">
                @foreach($mcCourses as $c)
                    <li class="d-flex align-items-center gap-2 py-1">
                        <i class="fas fa-book-open vt-muted"></i><span>{{ $c['name'] }}</span>
                        @if($mcExams->has($c['id']))<span class="vt-pill overridden ms-auto">{{ $mcExams->get($c['id'])->rating?->name }} theory</span>@endif
                    </li>
                @endforeach
            </ul>
        @endif

        <div class="vt-section-title">Exceptions</div>
        @php($mcAny = false)
        <ul class="list-unstyled small mb-0">
            @if($mcMeta && $mcMeta->isManual())
                @php($mcAny = true)
                <li class="py-1"><span class="vt-pill {{ $mcMeta->theory_state }}">{{ \App\Models\VatssaTrainingMeta::label($mcMeta->theory_state) }}</span>
                    on the current training, by {{ $mcUserName($mcMeta->theory_state_by) }}: {{ $mcMeta->theory_state_reason }}</li>
            @endif
            @foreach($mcPasses as $p)
                @php($mcAny = true)
                <li class="py-1"><span class="vt-pill overridden">{{ $p->rating?->name }} passed by override</span> by {{ $p->overrideBy?->name }}, {{ $p->finished_at?->toEuropeanDate() }}: {{ $p->override_reason }}</li>
            @endforeach
            @if($mcMeta?->moodle_override_by)
                @php($mcAny = true)
                <li class="py-1"><span class="vt-pill warn">Moodle waived</span> by {{ $mcUserName($mcMeta->moodle_override_by) }}: {{ $mcMeta->moodle_override_reason }}</li>
            @endif
            @if($mcMeta?->discord_override_by)
                @php($mcAny = true)
                <li class="py-1"><span class="vt-pill warn">Discord waived</span> by {{ $mcUserName($mcMeta->discord_override_by) }}: {{ $mcMeta->discord_override_reason }}</li>
            @endif
            @if($mcMeta && (int) $mcMeta->attempts_granted > 0)
                @php($mcAny = true)
                <li class="py-1"><span class="vt-pill muted">+{{ $mcMeta->attempts_granted }} exam attempts</span> granted on the current training</li>
            @endif
            @unless($mcAny)<li class="vt-muted">None.</li>@endunless
        </ul>
    </div>
</div>
@endif
