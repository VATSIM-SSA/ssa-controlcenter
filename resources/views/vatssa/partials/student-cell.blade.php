{{-- VATSSA: the Student cell of a training row: name (to the member page), CID, and what needs doing on this training
     (its open requests, as chips). Pass $t and $rows (its open requests, may be empty). --}}
<td><a href="{{ route('user.show', $t->user_id) }}" class="fw-semibold">{{ $t->user->name }}</a><div class="small vt-muted">{{ $t->user_id }}</div>
    @if(($rows ?? collect())->isNotEmpty())<div>@include('vatssa.requests._chips', ['rows' => $rows])</div>@endif</td>
