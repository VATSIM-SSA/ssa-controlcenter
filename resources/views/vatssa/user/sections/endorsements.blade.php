{{-- VATSSA (22 Dec): upstream's member page section, moved here unchanged so the old and the new layout share it. --}}
<div class="card shadow mb-4">
    <div class="card-header bg-primary py-3 d-flex flex-row align-items-center justify-content-between">
        <h6 class="m-0 fw-bold text-white">
            Endorsements
        </h6>
        @can('create', \App\Models\Endorsement::class)
            <a href="{{ route('endorsements.create.id', $user->id) }}" class="btn btn-icon btn-light"><i class="fas fa-plus"></i> Add new endorsement</a>
        @endcan
    </div>
    <div class="card-body d-flex flex-wrap gap-3">

        @if($endorsements->count() == 0)
            <p class="mb-0">No registered endorsements</p>
        @endif

        @foreach($endorsements as $endorsement)
            <div class="card bg-light mb-3 endorsement-card" data-endorsement-id="{{ $endorsement['id'] }}">
                <div class="card-header fw-bold">

                    @if($endorsement->revoked)
                        <i class="fas fa-circle-xmark text-danger" data-bs-toggle="tooltip" data-bs-placement="top" title="Revoked"></i>
                    @elseif($endorsement->expired)
                        <i class="fas fa-circle-minus text-danger" data-bs-toggle="tooltip" data-bs-placement="top" title="Expired"></i>
                    @else
                        <i class="fas fa-circle-check text-success" data-bs-toggle="tooltip" data-bs-placement="top" title="Active"></i>
                    @endif

                    {{ ucfirst(strtolower($endorsement->type)) }} Endorsement

                    @can('delete', [\App\Models\Endorsement::class, $endorsement])
                        <a href="{{ route('endorsements.delete', $endorsement->id) }}" class="text-muted float-end hover-red" data-bs-toggle="tooltip" data-bs-placement="top" title="Revoke" onclick="return confirm('Are you sure you want to revoke this endorsement?')"><i class="fas fa-trash"></i></a>
                    @endcan

                    @if($endorsement->type == 'SOLO' && isset($endorsement->valid_to))
                        @can('shorten', [\App\Models\Endorsement::class, $endorsement])
                            <span class="flatpickr">
                                <input type="text" style="width: 1px; height: 1px; visibility: hidden;" data-endorsement-id="{{ $endorsement['id'] }}" data-date="{{ $endorsement->valid_to->format('Y-m-d') }}" data-input>
                                <a role="button" class="input-button text-muted float-end hover-red text-decoration-none" data-bs-toggle="tooltip" data-bs-placement="top" title="Shorten expire date" data-toggle>
                                    <i class="fas fa-calendar-minus"></i>&nbsp;
                                </a>
                            </span>
                        @endcan
                    @endif
                </div>
                <div class="card-body">
                    <table class="table-card">
                        @if($endorsement->type == "FACILITY")
                            <tr class="spacing">
                                <th>Position</th>
                                <td>{{ $endorsement->ratings->first()->endorsement_type }} {{ $endorsement->ratings->first()->name }}</td>
                            </tr>
                            <tr>
                                <th>Issued</th>
                                <td>{{ $endorsement->valid_from->toEuropeanDate() }}</td>
                            </tr>
                            <tr class="spacing">
                                <th>Expire</th>
                                <td>{{ isset($endorsement->valid_to) ? $endorsement->valid_to->toEuropeanDateTime() : 'Never' }}</td>
                            </tr>
                            <tr>
                                <th>Issued by</th>
                                <td>{{ $endorsement->issuedBy?->name ?? 'System' }}</td>
                            </tr>
                            @if($endorsement->revoked)
                                <tr>
                                    <th>Revoked by</th>
                                    <td>{{ $endorsement->revokedBy?->name ?? 'System' }}</td>
                                </tr>
                            @endif
                        @elseif($endorsement->type == 'SOLO')
                            <tr class="spacing">
                                <th>Rating</th>
                                <td>{{ implode(', ', $endorsement->positions->pluck('callsign')->toArray()) }}</td>
                            </tr>
                            <tr>
                                <th>Issued</th>
                                <td>{{ $endorsement->valid_from->toEuropeanDate() }}</td>
                            </tr>
                            <tr class="spacing">
                                <th>Expire</th>
                                <td>{{ isset($endorsement->valid_to) ? $endorsement->valid_to->toEuropeanDateTime() : 'Never' }}</td>
                            </tr>
                            <tr>
                                <th>Issued by</th>
                                <td>{{ $endorsement->issuedBy?->name ?? 'System' }}</td>
                            </tr>
                            @if($endorsement->revoked)
                                <tr>
                                    <th>Revoked by</th>
                                    <td>{{ $endorsement->revokedBy?->name ?? 'System' }}</td>
                                </tr>
                            @endif
                        @elseif($endorsement->type == "VISITING")
                            <tr>
                                <th>Rating</th>
                                <td>{{ $endorsement->ratings->first()->name }}</td>
                            </tr>
                            <tr>
                                <th>Areas</th>
                                <td>{{ implode(', ', $endorsement->areas->pluck('name')->toArray()) }}</td>
                            </tr>
                            <tr>
                                <th>Issued</th>
                                <td>{{ $endorsement->valid_from->toEuropeanDate() }}</td>
                            </tr>
                            <tr class="spacing">
                                <th>Expire</th>
                                <td>{{ isset($endorsement->valid_to) ? $endorsement->valid_to->toEuropeanDateTime() : 'Never' }}</td>
                            </tr>
                            <tr>
                                <th>Issued by</th>
                                <td>{{ $endorsement->issuedBy?->name ?? 'System' }}</td>
                            </tr>
                            @if($endorsement->revoked)
                                <tr>
                                    <th>Revoked by</th>
                                    <td>{{ $endorsement->revokedBy?->name ?? 'System' }}</td>
                                </tr>
                            @endif
                        @elseif($endorsement->type == "EXAMINER")
                            <tr>
                                <th>Examining</th>
                                <td>{{ $endorsement->ratings->first()->name }}</td>
                            </tr>
                            <tr class="spacing">
                                <th>Areas</th>
                                <td>{{ implode(', ', $endorsement->areas->pluck('name')->toArray()) }}</td>
                            </tr>
                            <tr>
                                <th>Issued</th>
                                <td>{{ $endorsement->valid_from->toEuropeanDate() }}</td>
                            </tr>
                            <tr class="spacing">
                                <th>Expire</th>
                                <td>{{ isset($endorsement->valid_to) ? $endorsement->valid_to->toEuropeanDateTime() : 'Never' }}</td>
                            </tr>
                            <tr>
                                <th>Issued by</th>
                                <td>{{ $endorsement->issuedBy?->name ?? 'System' }}</td>
                            </tr>
                            @if($endorsement->revoked)
                                <tr>
                                    <th>Revoked by</th>
                                    <td>{{ $endorsement->revokedBy?->name ?? 'System' }}</td>
                                </tr>
                            @endif
                        @endif
                    </table>
                </div>
            </div>
        @endforeach
    </div>
</div>
