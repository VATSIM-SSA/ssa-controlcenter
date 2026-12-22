{{-- VATSSA (22 Dec): upstream's member page section, moved here unchanged so the old and the new layout share it. --}}
<div class="card shadow mb-4">
    <div class="card-header bg-primary py-3 d-flex flex-row align-items-center justify-content-between">
        <h6 class="m-0 fw-bold text-white">
            Trainings
        </h6>
        @can('create', \App\Models\Training::class)
            <a href="{{ route('training.create.id', $user->id) }}" class="btn btn-icon btn-light"><i class="fas fa-plus"></i> Add new training</a>
        @endcan
    </div>
    <div class="card-body {{ $trainings->count() == 0 ? '' : 'p-0' }}">

        @if($trainings->count() == 0)
            <p class="mb-0">No registered trainings</p>
        @else
            <div class="table-responsive">
                <table class="table table-sm table-leftpadded mb-0" width="100%" cellspacing="0">
                    <thead class="table-light">
                        <tr>
                            <th>State</th>
                            <th>Level</th>
                            <th>Area</th>
                            <th>Type</th>
                            <th>Applied</th>
                            <th>Ended</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($trainings as $training)
                        <tr>
                            <td>
                                <i class="{{ $training->status->icon() }} text-{{ $training->status->color() }}"></i>&ensp;<a href="/training/{{ $training->id }}">{{ $training->status->label() }}</a>{{ isset($training->paused_at) ? ' (PAUSED)' : '' }}
                            </td>
                            <td>
                                @if ( is_iterable($ratings = $training->ratings->toArray()) )
                                    @for( $i = 0; $i < sizeof($ratings); $i++ )
                                        @if ( $i == (sizeof($ratings) - 1) )
                                            {{ $ratings[$i]["name"] }}
                                        @else
                                            {{ $ratings[$i]["name"] . " + " }}
                                        @endif
                                    @endfor
                                @else
                                    {{ $ratings["name"] }}
                                @endif
                            </td>
                            <td>
                                {{ $training->area->name }}
                            </td>
                            <td>
                                <i class="{{ $types[$training->type]["icon"] }}"></i>&ensp;{{ $types[$training->type]["text"] }}
                            </td>
                            <td>
                                {{ $training->created_at->toEuropeanDate() }}
                            </td>
                            <td>
                                @if ($training->closed_at != null)
                                    {{ $training->closed_at->toEuropeanDate() }}
                                @else
                                    N/A
                                @endif
                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

    </div>
</div>
