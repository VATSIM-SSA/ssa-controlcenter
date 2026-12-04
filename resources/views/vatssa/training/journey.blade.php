{{-- VATSSA (4 Dec): what used to be My training, at the top of the student's own training page: where they are,
     what to do now, and the deadlines that close a training. Pass the array from VatssaTheoryPagesController::journey(). --}}
@php
    $step = 0;
    if ($training) {
        $done = $meta->theoryDone();
        $status = $training->status->value;
        // Without a mentor (the priority list, or on leave after losing one) the student is waiting for a mentor
        // again, not training (4 Dec).
        $noMentor = \App\Services\VatssaPipelines::inTraining($training) && $training->mentors->isEmpty();
        $step = match (true) {
            $noMentor => 2,
            $status >= 3 => 4,
            $status === 2 => 3,
            $done => 2,
            default => 1,
        };
    }
    $checkout = $training && \App\Services\VatssaTrainingRules::mentorFinishes($training); // the mentor's OK finishes it; a checkout is optional
    $steps = ['Applied', 'Theory', ($training && \App\Services\VatssaPipelines::isPriority($training)) ? 'Waiting for a mentor (priority list)' : 'Waiting for a mentor', 'Training', ...($checkout ? ($step === 4 ? [\App\Services\VatssaTrainingRules::isFss($training) ? 'Training session' : 'Checkout'] : []) : ['Exam'])];
@endphp
@if($passedToday)
    {{-- On the day of a passed practical exam (Daniël, 2 Dec). --}}
    <div class="vt-callout mb-4"><i class="fas fa-trophy"></i><div><strong>Congratulations, you passed.</strong><br>
        <span class="small">Your new rating is being processed at VATSIM: do not log on with it until VATSIM emails you, which can take up to 48 hours.@if((int) $passedToday->type === \App\Services\VatssaTrainingRules::STANDARD) You can apply for your next rating 7 days after this training was completed.@endif</span></div></div>
@endif
@if($training && $training->status->isOpen())
<div class="card shadow mb-4">
    <div class="card-body">
        <div class="vt-section-title mb-2"><span>Your training, step by step</span></div>
        <ol class="vt-steps">
            @foreach($steps as $i => $label)
                <li class="{{ $i < $step ? 'done' : ($i === $step ? 'current' : '') }}">{{ $label }}</li>
            @endforeach
        </ol>

        @if($meta->paused_until && $training->mentors->isEmpty())
            <div class="vt-callout mb-0"><i class="fas fa-pause"></i><div><strong>Your training is paused until {{ $meta->paused_until->toEuropeanDate() }}.</strong><br><span class="small">When it ends, you go on the priority list, ahead of everyone on the waiting list.</span></div></div>
        @elseif($meta->paused_until)
            <div class="vt-callout mb-0"><i class="fas fa-pause"></i><div><strong>Your training is paused until {{ $meta->paused_until->toEuropeanDate() }}.</strong><br><span class="small">It resumes by itself on that date.</span></div></div>
        @elseif($meta->isPaused($training))
            <div class="vt-callout mb-0"><i class="fas fa-pause"></i><div><strong>Your training is paused.</strong><br><span class="small">Training staff resume it with you.</span></div></div>
        @elseif($step === 1 && $exams->isEmpty())
            {{-- No exam linked to these ratings (3 Dec): there is no course to do. --}}
            <div class="vt-callout mb-0"><i class="fas fa-user-tie"></i><div><strong>Training staff will contact you about your theory.</strong></div></div>
        @elseif($step === 1 && $exams->contains(fn ($e) => ! $results->where('rating_id', $e->rating_id)->contains('passed', true)
            && $results->where('rating_id', $e->rating_id)->where('source', 'moodle')->where('passed', false)->whereNotNull('score_percent')->count() >= (int) config('vatssa.moodle.attempts_per_training', 3) + (int) $meta->attempts_granted))
            <div class="vt-callout danger mb-0"><i class="fas fa-circle-xmark"></i><div><strong>You have used all your attempts at the theory exam.</strong><br>
                <span class="small">Training staff will contact you about what happens next.</span></div></div>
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
            @php [$myPrio, $myPrioOf] = \App\Services\VatssaPipelines::priorityPosition($training) ?? [null, null]; @endphp
            <div class="vt-callout warn mb-0"><i class="fas fa-bolt"></i><div><strong>You are on the priority list{{ $myPrio ? ': number ' . $myPrio . ' of ' . $myPrioOf : '' }}.</strong><br><span class="small">The priority list is ahead of everyone on the {{ \App\Services\VatssaPipelines::of($training) }} waiting list. We will email you when a mentor is assigned.</span></div></div>
        @elseif($step === 2)
            <div class="vt-callout mb-0"><i class="fas fa-hourglass-half"></i><div><strong>You are on the waiting list for a mentor</strong> since {{ $meta->queue_date?->toEuropeanDate() }}.<br>
                <span class="small">The current average wait is {{ $wait }}.@if($queuePlace) You are number {{ $queuePlace }} in the list.@endif We email you when a mentor is assigned. Please answer the emails asking whether you are still interested.</span></div></div>
        @elseif($step === 3 && $training->mentors->isEmpty())
            <div class="vt-callout warn mb-0"><i class="fas fa-user-slash"></i><div><strong>Your mentor is no longer available.</strong><br><span class="small">Your progress is kept. You are on the priority list, ahead of everyone on the waiting list. We will email you when a mentor is assigned.</span></div></div>
        @elseif($step === 3 && $failedExam)
            <div class="vt-callout warn mb-0"><i class="fas fa-rotate-left"></i><div><strong>Your exam was not passed this time.</strong><br><span class="small">You carry on training with {{ $training->mentors->pluck('name')->implode(', ') }}, who will go through what to work on before the next attempt.</span></div></div>
        @elseif($step === 3)
            <div class="vt-callout mb-0"><i class="fas fa-chalkboard-user"></i><div><strong>Your mentor: {{ $training->mentors->pluck('name')->implode(', ') }}</strong><br><span class="small">Contact them through the VATSSA Discord to arrange your sessions. {{ \App\Models\VatssaRequest::showsMentorAsks($training) ? \App\Models\VatssaRequest::MENTOR_ASKS : '' }}</span></div></div>
        @else
            <div class="vt-callout mb-0"><i class="fas fa-flag-checkered"></i><div><strong>Next: your {{ $checkout ? \App\Services\VatssaTrainingRules::checkoutName($training) : 'exam' }}.</strong><br><span class="small">Training staff arrange it with you.</span></div></div>
        @endif

        {{-- An open interest check closes the training if missed, at any step (staff can send one with Check activity). --}}
        @php($vtInterest = \App\Models\TrainingInterest::where('training_id', $training->id)->whereNull('confirmed_at')->where('expired', 0)->where('deadline', '>', now())->latest('id')->first())
        @if($vtInterest)
            <div class="vt-callout danger mt-3 mb-0"><i class="fas fa-envelope-circle-check"></i><div><strong>Confirm you are still interested by {{ $vtInterest->deadline->toEuropeanDate() }}.</strong><br>
                <span class="small">{{ $training->mentors->isNotEmpty() ? 'If you do not, your training closes and your mentor is freed for another student.' : 'If you do not, your training closes and you lose your place.' }}</span>
                <a href="{{ route('training.confirm.interest', ['training' => $training->id, 'key' => $vtInterest->key]) }}" class="btn btn-sm btn-danger ms-2">Yes, I am still interested</a></div></div>
        @endif
        @if($step <= 2)
        <div class="vt-callout muted mt-3 mb-0"><i class="fas fa-envelope"></i><div><strong>Keep an eye on your email, spam folder included.</strong><br>
            <span class="small">From time to time we email to ask if you still want this training. Answer before the deadline in that email, or the training closes and your place is lost. We also email you when your theory is done, when a mentor is assigned and when your training is paused or resumed. Stay on the VATSSA Discord: leaving it closes your training.</span></div></div>
        @endif
    </div>
</div>

@endif
