{{-- VATSSA: the dialog behind each request chip: what was asked, what Done does, and Done or Decline (with a reason). Pass $requests. --}}
@can('vatssaRequests')
    @foreach($requests->filter(fn ($r) => Auth::user()->can('vatssaHandleRequest', $r)) as $r)
        <div class="modal fade vt-modal text-start" id="vtRqDone{{ $r->id }}" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" style="--vt-tone: #8e5cf0"><span class="icon"><i class="fas {{ $r->icon() }}"></i></span>{{ $r->label() }}: {{ $r->student?->name }}</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="current mb-2">{{ $r->message }}@if($r->until)<div class="small vt-muted mt-1">Until {{ $r->until->toEuropeanDate() }}</div>@endif</div>
                    <p class="small vt-muted mb-3">From {{ $r->creator?->name ?? 'Control Center' }}, {{ $r->created_at->toEuropeanDate() }}. {{ $r->doneText() }}</p>
                    @if($r->type === 'loa' && $r->training?->mentors->isNotEmpty())
                        <div class="mb-3">
                            @if($r->mentorChoice() !== null)
                                <div class="small"><i class="fas fa-user"></i> The mentor chose to <strong>{{ $r->release_mentor ? 'be released' : 'stay' }}</strong>.</div>
                            @else
                                <label class="form-label fw-semibold small mb-1">The mentor, {{ $r->training->getInlineMentors() }}</label>
                                <div class="form-check"><input class="form-check-input" type="radio" form="vtRqDoneForm{{ $r->id }}" name="release_mentor" value="keep" id="vtRqK{{ $r->id }}" checked><label class="form-check-label small" for="vtRqK{{ $r->id }}">Keep the mentor</label></div>
                                <div class="form-check"><input class="form-check-input" type="radio" form="vtRqDoneForm{{ $r->id }}" name="release_mentor" value="release" id="vtRqR{{ $r->id }}"><label class="form-check-label small" for="vtRqR{{ $r->id }}">Release the mentor (joins the priority list when the leave ends)</label></div>
                            @endif
                        </div>
                    @endif
                    @if($r->type === 'close')
                        <p class="small text-warning mb-2"><i class="fas fa-triangle-exclamation"></i> {{ \App\Services\VatssaTheoryStage::closeWarning($r->training) }}</p>
                        @can('update', $r->training)
                            <label class="form-label fw-semibold" for="vtRqClose{{ $r->id }}">Reason the student will see</label>
                            <input type="text" class="form-control mb-3" id="vtRqClose{{ $r->id }}" form="vtRqDoneForm{{ $r->id }}" name="closed_reason" minlength="3" maxlength="65" required placeholder="For example: no reply for 30 days">
                        @else
                            <p class="small text-warning"><i class="fas fa-lock"></i> You cannot close this training. In the Theory stage only the ATC Training Manager or an admin can.</p>
                        @endcan
                    @endif
                    <form method="POST" action="{{ route('vatssa.requests.decline', $r->id) }}" id="vtRqDeclineForm{{ $r->id }}" class="collapse">
                        @csrf
                        <label class="form-label fw-semibold" for="vtRqNote{{ $r->id }}">Why decline?</label>
                        <textarea class="form-control mb-2" id="vtRqNote{{ $r->id }}" name="note" rows="2" maxlength="500" required placeholder="The person who asked sees this"></textarea>
                        <button type="submit" class="btn btn-danger btn-sm">Decline</button>
                    </form>
                </div>
                <div class="modal-footer">
                    <a href="{{ route('training.show', $r->training_id) }}" class="btn btn-link me-auto">Open training</a>
                    <button type="button" class="btn btn-outline-danger" data-bs-toggle="collapse" data-bs-target="#vtRqDeclineForm{{ $r->id }}">Decline…</button>
                    @php [$rqGo, $rqGoIcon] = ['loa' => ['Pause training', 'fa-pause'], 'close' => ['Close training', 'fa-xmark'], 'complete_ok' => ['Complete training', 'fa-check'], 'no_show' => ['Count no-show', 'fa-user-xmark'], 'exam_result' => [str_starts_with((string) $r->message, \App\Models\VatssaRequest::EXAM_FAILED) ? 'Back to Active training' : 'Done', 'fa-check'], 'not_responding' => ['Send activity check', 'fa-envelope-circle-check'],
                        'exam_ready' => [$r->training && \App\Services\VatssaTrainingRules::mentorFinishes($r->training) ? 'Mark ready for the ' . \App\Services\VatssaTrainingRules::checkoutName($r->training) : 'Mark student ready for exam', 'fa-flag-checkered']][$r->type] ?? ['Done', 'fa-check']; @endphp
                    @if($r->type === 'solo')
                        {{-- No Done: the request closes by itself once the solo is issued (2 Dec). --}}
                        @can('create', [\App\Models\Endorsement::class, 'SOLO'])
                            <a href="{{ route('endorsements.create.id', $r->user_id) }}" class="btn btn-success"><i class="fas fa-clock"></i> Grant solo</a>
                        @endcan
                    @elseif($r->type === 'visiting_endorsement' && Auth::user()->cannot('create', [\App\Models\Endorsement::class, 'VISITING']))
                        <span class="small vt-muted"><i class="fas fa-lock"></i> Only staff who grant visiting endorsements</span>
                    @elseif(! in_array($r->type, ['close', 'complete_ok'], true) || Auth::user()->can('update', $r->training))
                    <form method="POST" action="{{ route('vatssa.requests.done', $r->id) }}" id="vtRqDoneForm{{ $r->id }}">@csrf<button type="submit" class="btn {{ $r->type === 'close' ? 'btn-danger' : 'btn-success' }}"><i class="fas {{ $rqGoIcon }}"></i> {{ $rqGo }}</button></form>
                    @endif
                </div>
            </div></div>
        </div>
    @endforeach
@endcan
