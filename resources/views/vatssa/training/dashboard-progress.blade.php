{{-- VATSSA: the student's own training at a glance, at the top of the dashboard. Only with the theory stage on and an open training. --}}
@if(\App\Services\VatssaTheoryStage::on())
@php
    $vatssaTraining = \App\Models\Training::where('user_id', Auth::id())->where('status', '>=', 0)->with('ratings', 'mentors')->latest('id')->first();
@endphp
@if($vatssaTraining)
    @include('vatssa.theory._style')
    @php
        $vatssaMeta = \App\Models\VatssaTrainingMeta::peek($vatssaTraining);
        $vatssaStatus = $vatssaTraining->status->value;
        $vatssaStep = match (true) {
            $vatssaStatus >= 3 => 4,
            $vatssaStatus === 2 => 3,
            $vatssaMeta->theoryDone() => 2,
            default => 1,
        };
        $vatssaCheckout = \App\Services\VatssaTrainingRules::mentorFinishes($vatssaTraining);
        $vatssaNext = match ($vatssaStep) {
            1 => $vatssaMeta->moodle_sync_state === 'no_account'
                ? 'Log in once to the training platform with your VATSIM account; we enrol you the moment you do.'
                : 'Complete the theory course and pass the exam on the training platform.',
            2 => 'You are on the waiting list for a mentor. The average wait is ' . app(\App\Services\VatssaWaitEstimates::class)->describe($vatssaTraining) . '.',
            3 => $vatssaTraining->mentors->isEmpty() ? 'You are on the priority list, ahead of everyone on the waiting list.' : 'Your mentor is ' . $vatssaTraining->mentors->pluck('name')->implode(', ') . '.',
            default => 'Next is your ' . ($vatssaCheckout ? \App\Services\VatssaTrainingRules::checkoutName($vatssaTraining) : 'exam') . '; training staff arrange it with you.',
        };
    @endphp
    <div class="card shadow mb-4">
        <div class="card-body">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <div><strong>Your {{ $vatssaTraining->getInlineRatings() }} training</strong> <span class="vt-muted small">· {{ $vatssaNext }}</span></div>
                <a href="{{ route('vatssa.my-training') }}" class="btn btn-sm btn-outline-primary">My training</a>
            </div>
            <ol class="vt-steps mb-0">
                @foreach(['Applied', 'Theory', 'Waiting for a mentor', 'Training', ...($vatssaCheckout ? ($vatssaStep === 4 ? ['Checkout'] : []) : ['Exam'])] as $i => $label)
                    <li class="{{ $i < $vatssaStep ? 'done' : ($i === $vatssaStep ? 'current' : '') }}">{{ $label }}</li>
                @endforeach
            </ol>
        </div>
    </div>
@endif
@endif
