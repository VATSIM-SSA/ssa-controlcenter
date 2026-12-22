{{-- VATSSA (22 Dec): upstream's member page section, moved here unchanged so the old and the new layout share it. --}}
<div class="card shadow mb-4">
    <div class="card-header bg-primary py-3 d-flex flex-row align-items-center justify-content-between">
        <h6 class="m-0 fw-bold text-white">
            Mentoring
        </h6>
        <a href="{{ route('user.reports', $user->id) }}" class="btn btn-icon btn-light"><i class="fas fa-file"></i> See reports</a>
    </div>
    <div class="card-body {{ $user->teaches->count() == 0 ? '' : 'p-0' }}">

        @if($user->teaches->count() == 0)
            <p class="mb-0">No registered students</p>
        @else
            <div class="table-responsive">
                <table class="table table-sm table-leftpadded mb-0" width="100%" cellspacing="0">
                    <thead class="table-light">
                        <tr>
                            <th data-sortable="true" data-filter-control="select">Teaches</th>
                            <th data-sortable="true" data-filter-control="input">Expires</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($user->teaches as $training)
                        <tr>
                            <td><a href="{{ route('user.show', $training->user->id) }}">{{ $training->user->name }}</a></td>
                            <td>{{ Carbon\Carbon::parse($user->teaches->find($training->id)->pivot->expire_at)->toEuropeanDate() }}</td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

    </div>
</div>
