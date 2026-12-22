{{-- VATSSA: the no-show dialogs (Daniël, 6 Dec). Add for staff who manage the training; the list for everyone who
     sees the count, with Remove for those staff. Included from training-dialogs. Reads $vt. --}}
@php
    $nsCounted = $vt->noShows->whereNull('removed_at');
    // The student sees the dates only: notes and removal reasons are staff text, like internal comments (review, 10 Dec).
    $nsStaffView = auth()->id() !== (int) $training->user_id;
@endphp

@if($vt->can->update && \App\Services\VatssaPipelines::inTraining($training))
    <x-vatssa.action-modal id="vtNoShowAdd" icon="fa-user-xmark" tone="#dc3545" title="Add a no-show" submit="Add no-show" submitClass="btn-danger" :action="route('vatssa.training.no-show', $training->id)"
        description="The student did not turn up for a session. It counts only if the session was agreed at least 24 hours ahead, or the student confirmed it. The student is emailed. Nothing closes by itself: staff decide.">
        <div class="current mb-3">So far: <strong>{{ \App\Models\VatssaNoShow::words($nsCounted->count()) }} on this training</strong></div>
        <label class="form-label fw-semibold" for="vtNoShowDate">Date of the session</label>
        <input type="date" class="form-control mb-3" id="vtNoShowDate" name="session_on" max="{{ now()->toDateString() }}" value="{{ now()->toDateString() }}" required>
        <label class="form-label fw-semibold" for="vtNoShowNote">Note <span class="vt-muted fw-normal">(optional)</span></label>
        <textarea class="form-control" id="vtNoShowNote" name="note" rows="2" maxlength="1000" placeholder="For example: agreed in the thread on Monday, no message"></textarea>
    </x-vatssa.action-modal>
@endif

@if($vt->noShows->isNotEmpty() || $vt->earlierNoShows->isNotEmpty())
    <div class="modal fade vt-modal text-start" id="vtNoShows" tabindex="-1" aria-labelledby="vtNoShowsLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-lg"><div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="vtNoShowsLabel" style="--vt-tone: #dc3545"><span class="icon"><i class="fas fa-user-xmark"></i></span>No-shows: {{ $nsCounted->count() }} on this training</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                @if($vt->noShows->isEmpty())<p class="vt-muted mb-0">None on this training.</p>@else
                <div class="table-responsive"><table class="table table-sm align-middle mb-0">
                    <thead><tr><th>Session</th><th>Recorded</th><th>Note</th><th></th></tr></thead>
                    <tbody>
                    @foreach($vt->noShows as $ns)
                        <tr @if($ns->removed_at) class="vt-muted" @endif>
                            <td>{{ $ns->session_on?->toEuropeanDate() ?? 'From a request' }}</td>
                            <td>{{ $ns->created_at->toEuropeanDate() }}@if($nsStaffView)<div class="small vt-muted">{{ $ns->creator?->name }}</div>@endif</td>
                            <td class="small">@if($nsStaffView){{ $ns->note }}@endif
                                @if($ns->removed_at)<div><span class="vt-pill muted">Removed {{ $ns->removed_at->toEuropeanDate() }}</span>@if($nsStaffView) {{ $ns->remover?->name }}: {{ $ns->removed_reason }}@endif</div>@endif</td>
                            <td class="text-end">
                                @if(! $ns->removed_at && $vt->can->update)
                                    <form method="POST" action="{{ route('vatssa.training.no-show.remove', [$training->id, $ns->id]) }}" class="d-flex gap-1 justify-content-end">
                                        @csrf
                                        <input type="text" class="form-control form-control-sm" name="reason" minlength="3" maxlength="500" required placeholder="Reason" aria-label="Reason for removing" style="max-width: 12rem">
                                        <button type="submit" class="btn btn-sm btn-outline-danger text-nowrap"><i class="fas fa-rotate-left"></i> Remove</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
                @endif
                @if($vt->earlierNoShows->isNotEmpty())
                    <h6 class="mt-4 mb-2">Earlier trainings <span class="vt-muted fw-normal">· {{ $vt->earlierNoShows->whereNull('removed_at')->count() }} counted, kept for good</span></h6>
                    <div class="table-responsive"><table class="table table-sm align-middle mb-0">
                        <thead><tr><th>Training</th><th>Session</th><th>Recorded</th><th>Note</th></tr></thead>
                        <tbody>
                        @foreach($vt->earlierNoShows as $ns)
                            <tr @if($ns->removed_at) class="vt-muted" @endif>
                                <td><a href="{{ route('training.show', $ns->training_id) }}">{{ $ns->training?->ratings->pluck('name')->implode(' + ') ?: 'Training ' . $ns->training_id }}</a>
                                    <div class="small vt-muted">{{ $ns->training?->created_at?->toEuropeanDate() }}</div></td>
                                <td>{{ $ns->session_on?->toEuropeanDate() ?? 'From a request' }}</td>
                                <td>{{ $ns->created_at->toEuropeanDate() }}@if($nsStaffView)<div class="small vt-muted">{{ $ns->creator?->name }}</div>@endif</td>
                                <td class="small">@if($nsStaffView){{ $ns->note }}@endif
                                    @if($ns->removed_at)<div><span class="vt-pill muted">Removed {{ $ns->removed_at->toEuropeanDate() }}</span>@if($nsStaffView) {{ $ns->remover?->name }}: {{ $ns->removed_reason }}@endif</div>@endif</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table></div>
                @endif
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button></div>
        </div></div>
    </div>
@endif
