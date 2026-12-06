{{-- VATSSA: the Student cell of a training row: name (to the training, 4 Dec), CID (to the member page), and what needs doing on this training
     (its open requests, as chips). Pass $t and $rows (its open requests, may be empty). --}}
<td><a href="{{ route('training.show', $t->id) }}" class="fw-semibold">{{ $t->user->name }}</a><div class="small">@can('view', $t->user)<a href="{{ route('user.show', $t->user_id) }}" class="vt-muted" title="Member page">{{ $t->user_id }}</a>@else<span class="vt-muted">{{ $t->user_id }}</span>@endcan</div>
    @php $scNoShows = \App\Models\VatssaNoShow::countFor((int) $t->id); @endphp
    @if($scNoShows > 0)<div><span class="vt-pill {{ \App\Models\VatssaNoShow::tone($scNoShows) }}" title="No-shows on this training"><i class="fas fa-user-xmark"></i>{{ $scNoShows }} no-show{{ $scNoShows === 1 ? '' : 's' }}</span></div>@endif
    @if(! empty($check))<div><span class="vt-pill warn" title="Activity check sent: the training closes if the student does not answer by {{ \Illuminate\Support\Carbon::parse($check)->toEuropeanDate() }}"><i class="fas fa-envelope-circle-check"></i>Activity check · {{ \Illuminate\Support\Carbon::parse($check)->format('d/m') }}</span></div>@endif
    @if(($rows ?? collect())->isNotEmpty())<div>@include('vatssa.requests._chips', ['rows' => $rows])</div>@endif</td>
