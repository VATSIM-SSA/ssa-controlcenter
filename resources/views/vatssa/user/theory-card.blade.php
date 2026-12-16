{{-- VATSSA: the member's theory exams, in place of upstream's Division Exams card. One row per exam; the attempts open underneath. --}}
@include('vatssa.theory._style')
@php
    $vatssaByRating = \App\Models\VatssaTheoryResult::where('user_id', $user->id)->with('rating', 'overrideBy')->orderBy('finished_at')->get()->groupBy('rating_id');
    $vatssaOpenTraining = \App\Models\Training::where('user_id', $user->id)->where('status', '>=', 0)->latest('id')->first();
    $vatssaMeta = $vatssaOpenTraining ? \App\Models\VatssaTrainingMeta::peek($vatssaOpenTraining) : null;
    $vatssaOld = \App\Models\VatssaArchivedExamResult::where('user_id', $user->id)->with('rating')->orderBy('finished_at')->get();
@endphp
<div class="card shadow mb-4">
    <div class="card-header bg-primary py-3 d-flex flex-row align-items-center justify-content-between">
        <h6 class="m-0 fw-bold text-white"><i class="fas fa-graduation-cap me-1"></i> Theory exams</h6>
        @if($vatssaMeta)
            <a href="{{ route('training.show', $vatssaOpenTraining->id) }}" class="vt-pill {{ $vatssaMeta->theory_state }}" style="background: var(--bs-body-bg); text-decoration: none" title="Open training">{{ \App\Models\VatssaTrainingMeta::label($vatssaMeta->theory_state) }}</a>
        @endif
    </div>
    <div class="card-body {{ $vatssaByRating->isEmpty() ? '' : 'p-0' }}">
        @if($vatssaByRating->isEmpty())
            <p class="mb-0 vt-muted">No theory exam attempts yet.</p>
        @else
            <div class="list-group list-group-flush">
                @foreach($vatssaByRating as $attempts)
                    @php
                        $passed = $attempts->contains('passed', true);
                        $override = $attempts->firstWhere('source', 'override');
                        $moodle = $attempts->where('source', 'moodle');
                        $best = $moodle->max('score_percent');
                    @endphp
                    <details class="list-group-item">
                        <summary class="d-flex align-items-center gap-2" style="cursor: pointer; list-style: none">
                            <strong style="min-width: 2.5rem">{{ $attempts->first()->rating?->name }}</strong>
                            <span class="vt-dots">@foreach($moodle->take(8) as $a)<span class="vt-dot {{ $a->passed ? 'pass' : ($a->score_percent === null ? 'pending' : 'fail') }}"></span>@endforeach</span>
                            <span class="small vt-muted">{{ $best !== null ? 'best ' . rtrim(rtrim(number_format($best, 2), '0'), '.') . '%' : '' }}</span>
                            <span class="ms-auto">
                                @if($override)<span class="vt-pill overridden">Passed by override</span>
                                @elseif($passed)<span class="vt-pill passed"><i class="fas fa-check"></i>Passed</span>
                                @else<span class="vt-pill not_passed">Not passed</span>@endif
                            </span>
                        </summary>
                        <div class="pt-2">
                            @foreach($attempts as $a)
                                <div class="d-flex align-items-center gap-2 small py-1">
                                    <span style="width: 4.5rem" class="vt-muted">{{ $a->source === 'override' ? 'Override' : 'Attempt ' . $a->attempt_number }}</span>
                                    @if($a->source === 'override')
                                        <span class="flex-grow-1">{{ Auth::user()->is($user) ? 'by the training staff' : 'by ' . $a->overrideBy?->name . ': ' . $a->override_reason }}</span>
                                    @else
                                        <div class="vt-bar flex-grow-1 {{ $a->passed ? 'good' : 'bad' }}"><span style="width: {{ max(2, min(100, $a->score_percent ?? 0)) }}%"></span></div>
                                        <span style="width: 3.2rem" class="text-end">{{ $a->score_percent !== null ? rtrim(rtrim(number_format($a->score_percent, 2), '0'), '.') . '%' : 'marking' }}</span>
                                    @endif
                                    <span class="vt-muted text-nowrap">{{ $a->finished_at?->toEuropeanDate() }}</span>
                                </div>
                            @endforeach
                        </div>
                    </details>
                @endforeach
            </div>
        @endif
        @if($vatssaOld->isNotEmpty())
            {{-- Old, archived exams (4 Dec): a record only, never a pass. --}}
            <div class="{{ $vatssaByRating->isEmpty() ? 'mt-3' : 'p-3 border-top' }}">
                <div class="small fw-semibold mb-1">Old exams <span class="vt-muted fw-normal">(record only, does not count as a pass)</span></div>
                @foreach($vatssaOld as $o)
                    <div class="d-flex align-items-center gap-2 small py-1">
                        <strong style="min-width: 2.5rem">{{ $o->rating?->name }}</strong>
                        <span class="flex-grow-1 vt-muted">{{ $o->exam }}</span>
                        <span class="{{ $o->passed ? 'text-success' : 'text-danger' }}">{{ rtrim(rtrim(number_format($o->grade, 2), '0'), '.') }}/{{ rtrim(rtrim(number_format($o->max_grade, 2), '0'), '.') }}</span>
                        <span class="vt-muted text-nowrap">{{ $o->finished_at?->toEuropeanDate() }}</span>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
</div>
