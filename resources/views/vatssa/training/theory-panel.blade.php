{{-- VATSSA: the theory card on a training. Seen by everyone who can open the training: student, assigned mentors, staff. --}}
@include('vatssa.theory._style')
@php
    $vatssaMeta = $vt->meta ?? \App\Models\VatssaTrainingMeta::peek($training);
    $vatssaExams = $vt->exams ?? app(\App\Services\VatssaTheory::class)->examsFor($training);
    $vatssaResults = \App\Models\VatssaTheoryResult::where('user_id', $training->user_id)->whereIn('rating_id', $vatssaExams->pluck('rating_id'))->orderBy('finished_at')->get()->groupBy('rating_id');
    // The student sees only their own emails, not the mentor's or staff's.
    $vatssaEmails = \App\Models\VatssaEmailLog::where('training_id', $training->id)
        ->when(Auth::user()->is($training->user), fn ($q) => $q->where('user_id', $training->user_id)->where('category', 'training'))->orderByDesc('sent_at')->limit(30)->get();
    $vatssaState = $vatssaMeta->theory_state;
    $vatssaNotes = ! Auth::user()->is($training->user); // staff reasons are not for the student
    $vatssaIcon = \App\Models\VatssaTrainingMeta::STATE_ICONS[$vatssaState] ?? 'fa-circle';
    $vatssaMoodle = $vatssaMeta->moodleBadge();
    $vatssaPerTraining = (int) config('vatssa.moodle.attempts_per_training', 3) + (int) $vatssaMeta->attempts_granted;
@endphp
<div class="card shadow mb-4">
    <div class="card-header bg-primary py-3 d-flex flex-row align-items-center justify-content-between">
        <h6 class="m-0 fw-bold text-white"><i class="fas fa-graduation-cap me-1"></i> Theory</h6>
        <span class="vt-pill {{ $vatssaState }}" style="background: var(--bs-body-bg)"><i class="fas {{ $vatssaIcon }}"></i>{{ \App\Models\VatssaTrainingMeta::label($vatssaState) }}</span>
    </div>
    <div class="card-body">
        @if($training->status->isOpen() && $vatssaMeta->moodle_sync_state === 'failed')
            <div class="vt-callout danger mb-3"><i class="fas fa-triangle-exclamation"></i><div>
                <strong>Moodle sync failing</strong> since {{ $vatssaMeta->moodle_sync_since?->toEuropeanDateTime() }}.@if($vatssaNotes)<br><span class="small">{{ $vatssaMeta->moodle_sync_error }}</span>@endif
                @can('update', $training)
                    <form method="POST" action="{{ route('vatssa.training.moodle-retry', $training->id) }}" class="mt-2">@csrf<button class="btn btn-sm btn-outline-danger"><i class="fas fa-arrows-rotate"></i> Try again now</button></form>
                @endcan
            </div></div>
        @elseif($training->status->isOpen() && $vatssaMeta->moodle_sync_state === 'no_account')
            <div class="vt-callout warn mb-3"><i class="fas fa-user-clock"></i><div>
                <strong>Waiting for the first Moodle login.</strong><br><span class="small">The student is enrolled the moment they log in to the training platform with VATSIM.</span>
            </div></div>
        @endif

        @if($vatssaMeta->theory_state_reason && $vatssaMeta->isManual())
            <div class="vt-callout mb-3"><i class="fas fa-user-shield"></i><div class="small">
                <strong>{{ \App\Models\VatssaTrainingMeta::label($vatssaState) }}</strong>{{ $vatssaState === 'overridden' && $vatssaMeta->override_scope === 'training' ? ' (this training only)' : '' }}
                by {{ $vatssaNotes ? ($vatssaMeta->stateBy?->name ?? 'the system') : 'the training staff' }}@if($vatssaMeta->theory_state_at), {{ $vatssaMeta->theory_state_at->toEuropeanDate() }}@endif @if($vatssaNotes)<br>{{ $vatssaMeta->theory_state_reason }}@endif
            </div></div>
        @endif

        <dl class="vt-kv">
            <div><dt>Moodle</dt><dd><span class="vt-pill {{ $vatssaMoodle[1] }}"><i class="fas {{ $vatssaMoodle[2] }}"></i>{{ $vatssaMoodle[0] }}</span></dd></div>
            @if(\App\Services\VatssaPipelines::isWaiting($training)) {{-- not once training has started or closed --}}
            <div><dt>Waiting list</dt><dd>
                @if($vatssaMeta->queue_date)
                    Since {{ $vatssaMeta->queue_date->toEuropeanDate() }}<br><small>{{ (int) $vatssaMeta->queue_date->diffInDays(now(), true) }} days</small>
                @else
                    <span class="vt-muted">After theory</span>
                @endif
            </dd></div>
            @endif
            @if($vatssaMeta->paused_until)
                <div><dt>Paused until</dt><dd>{{ $vatssaMeta->paused_until->toEuropeanDate() }}<br><small>{{ $vatssaMeta->pause_reason }}</small></dd></div>
            @endif
            @if($vatssaMeta->attempts_granted)
                <div><dt>Extra attempts</dt><dd>{{ $vatssaMeta->attempts_granted }} granted</dd></div>
            @endif
            @if($vatssaMeta->discord_override_by)
                <div><dt>Discord</dt><dd><span class="vt-pill warn" title="{{ $vatssaNotes ? $vatssaMeta->discord_override_reason : '' }}"><i class="fas fa-users-slash"></i>Waived</span></dd></div>
            @endif
        </dl>

        @foreach($vatssaExams as $exam)
            @php
                $attempts = $vatssaResults->get($exam->rating_id, collect());
                $moodleAttempts = $attempts->where('source', 'moodle');
                $passed = $attempts->contains('passed', true);
            @endphp
            <div class="vt-section-title">
                <span>{{ $exam->rating->name }} exam</span>
                <span class="d-flex align-items-center gap-2">
                    <span class="vt-dots" title="{{ $moodleAttempts->count() }} attempt(s)">
                        @foreach($moodleAttempts->take(10) as $a)<span class="vt-dot {{ $a->passed ? 'pass' : ($a->score_percent === null ? 'pending' : 'fail') }}"></span>@endforeach
                        @unless($passed || $vatssaMeta->theoryDone())@for($i = $moodleAttempts->count(); $i < min($vatssaPerTraining, 10); $i++)<span class="vt-dot"></span>@endfor @endunless
                    </span>
                    @if($passed)<span class="vt-pill passed"><i class="fas fa-check"></i>Passed</span>@endif
                </span>
            </div>
            @if(! $passed && ! $vatssaMeta->theoryDone() && $moodleAttempts->where('passed', false)->whereNotNull('score_percent')->count() >= $vatssaPerTraining)
                <div class="vt-callout danger mb-2 small"><i class="fas fa-circle-xmark"></i><div>
                    @if($vatssaNotes)<strong>All attempts used.</strong> Grant extra attempts, or close the training.
                    @else<strong>You have used all {{ $vatssaPerTraining }} attempts at the {{ $exam->rating->name }} theory exam.</strong> Training staff will contact you about what happens next.@endif
                </div></div>
            @endif
            @if($attempts->isEmpty() && $vatssaMeta->theoryDone())
                <p class="vt-muted small mb-0">No attempts on record: the theory already counts as done.</p>
            @elseif($attempts->isEmpty())
                <p class="vt-muted small mb-0">No attempts yet.</p>
            @else
                <table class="table table-sm vt-table mb-0 small">
                    <thead><tr><th>#</th><th>Result</th><th style="width: 35%">Score</th><th>Date</th></tr></thead>
                    <tbody>
                    @foreach($attempts as $a)
                        <tr>
                            <td>{{ $a->source === 'override' ? '' : $a->attempt_number }}</td>
                            <td>
                                @if($a->source === 'override')<span class="vt-pill overridden">Override</span>
                                @elseif($a->passed)<span class="vt-pill passed">Passed</span>
                                @elseif($a->score_percent === null)<span class="vt-pill warn">Being marked</span>
                                @else<span class="vt-pill danger">Not passed</span>@endif
                            </td>
                            <td>
                                @if($a->score_percent !== null)
                                    <div class="d-flex align-items-center gap-2"><div class="vt-bar flex-grow-1 {{ $a->passed ? 'good' : 'bad' }}"><span style="width: {{ max(2, min(100, $a->score_percent)) }}%"></span></div><span>{{ rtrim(rtrim(number_format($a->score_percent, 2), '0'), '.') }}%</span></div>
                                @endif
                            </td>
                            <td class="text-nowrap">{{ $a->finished_at?->toEuropeanDate() }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @endif
        @endforeach
        @if($vatssaExams->isEmpty())
            <p class="vt-muted small mt-3 mb-0"><i class="fas fa-circle-info"></i> No theory exam is linked to the ratings on this training. It waits until staff use Pass by override.</p>
        @endif

        @if($vatssaEmails->isNotEmpty())
            <div class="vt-section-title"><span>Emails</span><span class="vt-muted text-lowercase">{{ $vatssaEmails->count() }}</span></div>
            @foreach($vatssaEmails as $mail)
                <div class="vt-mail">
                    <i class="fas fa-envelope"></i>
                    <div class="flex-grow-1">
                        @if($mail->body)
                            <details><summary><strong>{{ $mail->subject }}</strong> <span class="when">{{ $mail->sent_at->toEuropeanDateTime() }}</span></summary><div class="body">{{ $mail->body }}</div></details>
                        @else
                            <strong>{{ $mail->subject }}</strong> <span class="when">{{ $mail->sent_at->toEuropeanDateTime() }}</span>
                        @endif
                    </div>
                </div>
            @endforeach
        @endif
    </div>
</div>
