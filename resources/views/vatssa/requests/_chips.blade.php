{{-- VATSSA: a training's open requests as small chips on a list row ("action needed"). A coordinator clicks one to
     mark it done or decline it (dialogs from _modals). Pass $rows (the open requests of this training). --}}
@foreach($rows as $r)
    @php $age = (int) $r->created_at->diffInDays(now(), true); $cls = trim(($age > 7 ? 'late' : '') . ($r->isSpecial() ? ' special' : '')); @endphp
    @if(Auth::user()->can('vatssaHandleRequest', $r))
        <button type="button" class="vt-action {{ $cls }}" data-bs-toggle="modal" data-bs-target="#vtRqDone{{ $r->id }}" title="{{ $r->message }}">
            <i class="fas {{ $r->icon() }}"></i>{{ $r->label() }}<span>{{ $age }}d</span></button>
    @else
        <span class="vt-action {{ $cls }}" title="{{ $r->message }}"><i class="fas {{ $r->icon() }}"></i>{{ $r->label() }}<span>{{ $age }}d</span></span>
    @endif
@endforeach
