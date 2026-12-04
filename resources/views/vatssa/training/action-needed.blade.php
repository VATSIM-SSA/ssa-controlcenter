{{-- VATSSA: what staff must handle on this training (open requests, old tasks, an activity check waiting), in the
     Actions card of the training page (4 Dec). Reads $vt, $training and upstream's $relatedTasks. --}}
@php
    $shViewer = false;
    $shOldTasks = collect($relatedTasks ?? [])->where('status', \App\Helpers\TaskStatus::PENDING);
    $shInterest = \App\Models\TrainingInterest::where('training_id', $training->id)->whereNull('confirmed_at')->where('expired', \App\Helpers\InterestStatus::NOT_EXPIRED)->where('deadline', '>', now())->latest('id')->first();
@endphp
    @if(! $shViewer && ($vt->openRequests->isNotEmpty() || $shOldTasks->isNotEmpty() || $shInterest))
        <div class="vt-needs mb-3">
            <div class="lbl"><i class="fas fa-hand"></i> Action needed</div>
            @foreach($vt->openRequests as $r)
                <div class="row-item {{ $r->isSpecial() ? 'special' : '' }}">
                    <i class="fas {{ $r->icon() }}"></i>
                    <div class="flex-grow-1"><strong>{{ $r->label() }}</strong>@if($r->until) <span class="vt-muted">until {{ $r->until->toEuropeanDate() }}</span>@endif
                        <span class="vt-muted">· {{ $r->creator?->name ?? 'Control Center' }}, {{ (int) $r->created_at->diffInDays(now(), true) }} days ago</span>
                        <div class="small">{{ $r->message }}</div></div>
                    @can('vatssaHandleRequest', $r)<button type="button" class="btn btn-sm btn-outline-success" data-bs-toggle="modal" data-bs-target="#vtRqDone{{ $r->id }}">Handle</button>
                    @else<span class="vt-who" title="Special requests are for the ATC Training Manager or an admin"><i class="fas fa-lock"></i> ATM or admin</span>@endcan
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
