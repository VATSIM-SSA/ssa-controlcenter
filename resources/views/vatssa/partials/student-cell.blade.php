{{-- VATSSA: the Student cell of a training row: name (to the training, 4 Dec), CID (to the member page), and what needs doing on this training
     (its open requests, as chips). Pass $t and $rows (its open requests, may be empty). --}}
<td><a href="{{ route('training.show', $t->id) }}" class="fw-semibold">{{ $t->user->name }}</a><div class="small">@can('view', $t->user)<a href="{{ route('user.show', $t->user_id) }}" class="vt-muted" title="Member page">{{ $t->user_id }}</a>@else<span class="vt-muted">{{ $t->user_id }}</span>@endcan</div>
    @if(($rows ?? collect())->isNotEmpty())<div>@include('vatssa.requests._chips', ['rows' => $rows])</div>@endif</td>
