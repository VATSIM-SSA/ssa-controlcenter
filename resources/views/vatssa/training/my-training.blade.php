@extends('layouts.app')

@section('title', 'My training')

@section('content')
@include('vatssa.theory._style')
@php
    $step = 0;
    if ($training) {
        $done = $meta->theoryDone();
        $status = $training->status->value;
        $step = match (true) {
            $status >= 3 => 4,
            $status === 2 => 3,
            $done => 2,
            default => 1,
        };
    }
    $checkout = $training && \App\Services\VatssaTrainingRules::mentorFinishes($training); // the mentor's OK finishes it; a checkout is optional
    $steps = ['Applied', 'Theory', 'Waiting for a mentor', 'Training', ...($checkout ? ($step === 4 ? ['Checkout'] : []) : ['Exam'])];
@endphp

@if($passedToday)
    {{-- On the day of a passed practical exam (Daniël, 2 Dec). --}}
    <div class="vt-callout mb-4"><i class="fas fa-trophy"></i><div><strong>Congratulations, you passed.</strong><br>
        <span class="small">Your new rating is being processed at VATSIM: do not log on with it until VATSIM emails you, which can take up to 48 hours.@if((int) $passedToday->type === \App\Services\VatssaTrainingRules::STANDARD) You can apply for your next rating 7 days after this training was completed.@endif</span></div></div>
@endif
@if(! $training)
    <div class="card shadow mb-4"><div class="card-body text-center py-5">
        <i class="fas fa-route fa-2x mb-3 vt-muted"></i>
        <h5>You have no open training</h5>
        <p class="vt-muted mb-3">Apply from the dashboard. Join the VATSSA Discord first: mentoring and exams happen there.</p>
        <a href="{{ route('dashboard') }}" class="btn btn-primary">Go to the dashboard</a>
    </div></div>
@else
<div class="card shadow mb-4">
    <div class="card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-4">
            <div>
                <h5 class="mb-0">{{ $training->getInlineRatings() }} training</h5>
                <div class="vt-muted small">{{ $training->area?->name }} · applied {{ $training->created_at->toEuropeanDate() }}</div>
            </div>
            <a href="{{ route('training.show', $training->id) }}" class="btn btn-sm btn-outline-primary">Open your training page</a>
        </div>
        <ol class="vt-steps">
            @foreach($steps as $i => $label)
                <li class="{{ $i < $step ? 'done' : ($i === $step ? 'current' : '') }}">{{ $label }}</li>
            @endforeach
        </ol>

        @if($meta->paused_until && $training->mentors->isEmpty())
            <div class="vt-callout mb-0"><i class="fas fa-pause"></i><div><strong>Your training is paused until {{ $meta->paused_until->toEuropeanDate() }}.</strong><br><span class="small">When it ends, you go on the priority list for the next free mentor.</span></div></div>
        @elseif($meta->paused_until)
            <div class="vt-callout mb-0"><i class="fas fa-pause"></i><div><strong>Your training is paused until {{ $meta->paused_until->toEuropeanDate() }}.</strong><br><span class="small">It resumes by itself on that date.</span></div></div>
        @elseif($meta->isPaused($training))
            <div class="vt-callout mb-0"><i class="fas fa-pause"></i><div><strong>Your training is paused.</strong><br><span class="small">Training staff resume it with you.</span></div></div>
        @elseif($step === 1 && $meta->moodle_sync_state === 'no_account')
            <div class="vt-callout warn mb-0"><i class="fas fa-right-to-bracket"></i><div><strong>What to do now: log in to the training platform once.</strong><br>
                <span class="small">Go to <a href="{{ config('vatssa.moodle.public_url') }}" target="_blank">{{ config('vatssa.moodle.public_url') }}</a> and log in with your VATSIM account. We enrol you in the theory course the moment you do.</span></div></div>
        @elseif($step === 1 && (int) $training->type !== \App\Services\VatssaTrainingRules::STANDARD)
            {{-- Exam-only types (2 Dec): the override group opens the exam without the course. --}}
            @php $myExam = $exams->first(); $myLink = $myExam ? rtrim((string) config('vatssa.moodle.public_url'), '/') . '/course/view.php?id=' . $myExam->moodle_course_id : config('vatssa.moodle.public_url'); @endphp
            <div class="vt-callout mb-0"><i class="fas fa-book-open"></i><div><strong>What to do now: the theory exam.</strong><br>
                <span class="small">You can go straight to the {{ $training->getInlineRatings() }} theory exam: <a href="{{ $myLink }}" target="_blank">{{ $myLink }}</a>. The course is there for reference. You have 3 attempts, at least 24 hours apart.</span></div></div>
        @elseif($step === 1)
            <div class="vt-callout mb-0"><i class="fas fa-book-open"></i><div><strong>What to do now: complete the theory course and pass the exam.</strong><br>
                <span class="small">It is at your own pace, on the <a href="{{ config('vatssa.moodle.public_url') }}" target="_blank">training platform</a>. You join the waiting list for a mentor only once you pass (it can take up to an hour before it shows here). The current average wait, counted from then, is {{ $wait }}.</span></div></div>
        @elseif(\App\Services\VatssaPipelines::isPriority($training, $meta))
            <div class="vt-callout warn mb-0"><i class="fas fa-bolt"></i><div><strong>You are on the priority list.</strong><br><span class="small">You get the next free {{ $training->getInlineRatings() }} mentor before anyone on the waiting list. We will email you when one is assigned.</span></div></div>
        @elseif($step === 2)
            <div class="vt-callout mb-0"><i class="fas fa-hourglass-half"></i><div><strong>You are on the waiting list for a mentor</strong> since {{ $meta->queue_date?->toEuropeanDate() }}.<br>
                <span class="small">The current average wait is {{ $wait }}.@if($queuePlace) You are number {{ $queuePlace }} in the list.@endif We email you when a mentor is assigned. Please answer the emails asking whether you are still interested.</span></div></div>
        @elseif($step === 3 && $training->mentors->isEmpty())
            <div class="vt-callout warn mb-0"><i class="fas fa-user-slash"></i><div><strong>Your mentor is no longer available.</strong><br><span class="small">Your progress is kept. You are on the priority list: you get the next free mentor before anyone on the waiting list.</span></div></div>
        @elseif($step === 3 && $failedExam)
            <div class="vt-callout warn mb-0"><i class="fas fa-rotate-left"></i><div><strong>Your exam was not passed this time.</strong><br><span class="small">You carry on training with {{ $training->mentors->pluck('name')->implode(', ') }}, who will go through what to work on before the next attempt.</span></div></div>
        @elseif($step === 3)
            <div class="vt-callout mb-0"><i class="fas fa-chalkboard-user"></i><div><strong>Your mentor: {{ $training->mentors->pluck('name')->implode(', ') }}</strong><br><span class="small">Contact them through the VATSSA Discord to arrange your sessions. {{ \App\Models\VatssaRequest::showsMentorAsks($training) ? \App\Models\VatssaRequest::MENTOR_ASKS : '' }}</span></div></div>
        @else
            <div class="vt-callout mb-0"><i class="fas fa-flag-checkered"></i><div><strong>Next: your {{ $checkout ? 'checkout' : 'exam' }}.</strong><br><span class="small">Training staff arrange it with you.</span></div></div>
        @endif

        {{-- An open interest check closes the training if missed, at any step (staff can send one with Check activity). --}}
        @php($vtInterest = \App\Models\TrainingInterest::where('training_id', $training->id)->whereNull('confirmed_at')->where('expired', 0)->where('deadline', '>', now())->latest('id')->first())
        @if($vtInterest)
            <div class="vt-callout danger mt-3 mb-0"><i class="fas fa-envelope-circle-check"></i><div><strong>Confirm you are still interested by {{ $vtInterest->deadline->toEuropeanDate() }}.</strong><br>
                <span class="small">If you do not, your training closes and you lose your place.</span>
                <a href="{{ route('training.confirm.interest', ['training' => $training->id, 'key' => $vtInterest->key]) }}" class="btn btn-sm btn-danger ms-2">Yes, I am still interested</a></div></div>
        @endif
        @if($step <= 2)
        <div class="vt-callout muted mt-3 mb-0"><i class="fas fa-envelope"></i><div><strong>Keep an eye on your email, spam folder included.</strong><br>
            <span class="small">From time to time we email to ask if you still want this training. Answer before the deadline in that email, or the training closes and your place is lost. We also email you when your theory is done, when a mentor is assigned and when your training is paused or resumed. Stay on the VATSSA Discord: leaving it closes your training.</span></div></div>
        @endif
    </div>
</div>

<div class="row">
    <div class="col-xl-6">
        <div class="card shadow mb-4">
            <div class="card-header bg-primary py-3"><h6 class="m-0 fw-bold text-white"><i class="fas fa-graduation-cap me-1"></i> Your theory exams</h6></div>
            <div class="card-body">
                @forelse($exams as $exam)
                    @php($mine = $results->where('rating_id', $exam->rating_id)->sortBy('finished_at'))
                    <div class="vt-section-title"><span>{{ $exam->rating->name }}</span>
                        @if($mine->contains('passed', true))<span class="vt-pill passed"><i class="fas fa-check"></i>Passed</span>@else<span class="vt-dots">@foreach($mine as $a)<span class="vt-dot {{ $a->passed ? 'pass' : 'fail' }}"></span>@endforeach</span>@endif
                    </div>
                    @foreach($mine as $a)
                        <div class="d-flex align-items-center gap-3 small py-1">
                            <span class="vt-muted" style="width: 5rem">{{ $a->source === 'override' ? 'Override' : 'Attempt ' . $a->attempt_number }}</span>
                            <div class="vt-bar flex-grow-1 {{ $a->passed ? 'good' : 'bad' }}"><span style="width: {{ max(2, min(100, $a->score_percent ?? ($a->passed ? 100 : 0))) }}%"></span></div>
                            <span style="width: 3.5rem" class="text-end">{{ $a->score_percent !== null ? rtrim(rtrim(number_format($a->score_percent, 2), '0'), '.') . '%' : '' }}</span>
                            <span class="vt-muted">{{ $a->finished_at?->toEuropeanDate() }}</span>
                        </div>
                    @endforeach
                    @if($mine->isEmpty())<p class="vt-muted small mb-0">No attempts yet. You have 3, with at least 24 hours between them.</p>@endif
                @empty
                    <p class="vt-muted mb-0">There is no theory exam for this training.</p>
                @endforelse
            </div>
        </div>
    </div>
    <div class="col-xl-6">
        <div class="card shadow mb-4">
            <div class="card-header bg-primary py-3"><h6 class="m-0 fw-bold text-white"><i class="fas fa-envelope me-1"></i> Emails we sent you</h6></div>
            <div class="card-body">
                @forelse($emails as $mail)
                    <div class="vt-mail"><i class="fas fa-envelope"></i><div class="flex-grow-1"><details><summary><strong>{{ $mail->subject }}</strong> <span class="when">{{ $mail->sent_at->toEuropeanDateTime() }}</span></summary><div class="body">{{ $mail->body }}</div></details></div></div>
                @empty
                    <p class="vt-muted mb-0">None yet.</p>
                @endforelse
            </div>
        </div>
    </div>
</div>
@endif
@endsection
