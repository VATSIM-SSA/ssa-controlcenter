{{-- VATSSA: the Request button. Mentors and coordinators raise requests and tasks, the student asks for leave or to close; what each
     may raise is VatssaRequest::raisableTypes(). Everything lands on Open requests, for the training staff of this training's area. --}}
@php
    $rqTypes = \App\Models\VatssaRequest::raisableTypes($training, Auth::user());
    $rqOpen = \App\Models\VatssaRequest::openTypes($training, Auth::user());
    $rqText = [
        'solo' => [$training->status === \App\Helpers\TrainingStatus::AWAITING_EXAM
            ? 'Ask for a solo endorsement for ' . $training->user->first_name . ', for example to bridge to the exam date.'
            : 'Ask for a solo endorsement for ' . $training->user->first_name . '.', 'Which position, until when, and why the student is ready'],
        'complete_ok' => ['Tell the training staff that ' . $training->user->first_name . ' is ready to complete this training. When staff accept, it is completed. A checkout is optional.', 'What the student has shown; anything staff should know'],
        'exam_ready' => [\App\Services\VatssaTrainingRules::mentorFinishes($training)
            ? 'Ask for an optional checkout. When staff accept, the training moves to Awaiting exam.'
            : $training->user->first_name . ' is ready for the practical exam. When staff accept, the training moves to Awaiting exam.', 'What the student has covered; any dates that suit them'],
        'close' => Auth::user()->is($training->user)
            ? ['Ask the training staff to close your training. It stays open until they accept, and you are emailed when it closes. The training staff and your mentor can read what you write here.', 'Why you want to stop']
            : ['Ask for this training to be closed. Whoever approves it writes the reason the student sees; the student does not see this message.', 'Why it should close'],
        'loa' => ['Ask to pause the training. When staff accept, it is paused until the end date and the student is emailed' . (Auth::user()->is($training->user) ? '.' : ' with the reason you write here.'), 'For example: exams until the end of the month'],
        'other' => ['A task on this training for the coordinators. It shows on Open requests and highlights the training until someone marks it done.', 'For example: student asked to change area; check their availability'],
    ];
@endphp
@if($rqTypes)
    <div class="dropdown d-inline-block">
        <button class="btn btn-sm btn-light btn-icon dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false"><i class="fas fa-hand"></i> Request</button>
        <ul class="dropdown-menu dropdown-menu-end vt-menu shadow">
            <li><h6 class="dropdown-header">Goes to the training staff for {{ $training->area?->name }}</h6></li>
            @foreach($rqTypes as $key)
                @php [$label, $icon] = [\App\Models\VatssaRequest::labelFor($key, $training), \App\Models\VatssaRequest::TYPES[$key][1]]; @endphp
                <li>
                    @if(in_array($key, $rqOpen, true))
                        <span class="dropdown-item disabled"><i class="fas {{ $icon }}"></i><span>{{ $label }}<span class="desc">Already waiting for staff</span></span></span>
                    @else
                        <button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#vtRq{{ Str::studly($key) }}"><i class="fas {{ $icon }}"></i><span>{{ $label }}</span></button>
                    @endif
                </li>
            @endforeach
        </ul>
    </div>

    @foreach(array_diff($rqTypes, $rqOpen) as $key)
        @php [$label, $icon] = [\App\Models\VatssaRequest::labelFor($key, $training), \App\Models\VatssaRequest::TYPES[$key][1]]; @endphp
        <x-vatssa.action-modal :id="'vtRq' . Str::studly($key)" :icon="$icon" :title="($key === 'other' ? 'Add task' : 'Request: ' . $label)" submit="Send" :action="route('vatssa.training.request', $training->id)" :description="$rqText[$key][0]">
            <input type="hidden" name="type" value="{{ $key }}">
            @if($key === 'loa')
                <label class="form-label fw-semibold" for="vtRqUntil">Until</label>
                <input type="date" class="form-control mb-3" id="vtRqUntil" name="until" min="{{ now()->addDay()->format('Y-m-d') }}" required>
                @if($training->mentors->contains(Auth::user()))
                    <label class="form-label fw-semibold">During the leave</label>
                    <div class="form-check"><input class="form-check-input" type="radio" name="release_mentor" value="keep" id="vtRqKeep" checked>
                        <label class="form-check-label" for="vtRqKeep">I stay {{ $training->user->first_name }}'s mentor</label></div>
                    <div class="form-check mb-3"><input class="form-check-input" type="radio" name="release_mentor" value="release" id="vtRqRelease">
                        <label class="form-check-label" for="vtRqRelease">Release me <span class="vt-muted small d-block">{{ $training->user->first_name }} joins the priority list on the day the leave ends.</span></label></div>
                @elseif($training->mentors->isNotEmpty())
                    <p class="small vt-muted">{{ Auth::user()->is($training->user) ? 'Training staff decide whether your mentor stays during the leave.' : 'Whoever pauses the training decides whether the mentor stays.' }}</p>
                @endif
            @endif
            <label class="form-label fw-semibold" for="vtRqMsg{{ $key }}">{{ $key === 'loa' ? 'Reason' : 'Message' }}</label>
            <textarea class="form-control" id="vtRqMsg{{ $key }}" name="message" rows="3" maxlength="1000" required placeholder="{{ $rqText[$key][1] }}"></textarea>
        </x-vatssa.action-modal>
    @endforeach
@endif
