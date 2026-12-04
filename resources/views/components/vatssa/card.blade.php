{{-- VATSSA: the one card every VATSSA section uses, so the pages look and read the same. A primary header with an
     icon, the title, an optional count (red when $alert and above zero) and an optional note or actions on the right;
     the body has no padding by default because most sections hold a table. --}}
@props(['title', 'icon' => null, 'count' => null, 'alert' => false, 'note' => null, 'bodyClass' => 'p-0', 'collapsible' => false])
<div {{ $attributes->merge(['class' => 'card shadow mb-4' . ($collapsible ? ' vt-collapsible' : '')]) }}>
    <div class="card-header bg-primary py-3 d-flex flex-wrap align-items-center gap-2" @if($collapsible) role="button" tabindex="0" aria-expanded="false" @endif>
        @if($collapsible)<i class="fas fa-chevron-right vt-chev"></i>@endif
        <h6 class="m-0 fw-bold text-white">@if($icon)<i class="fas {{ $icon }} me-1"></i>@endif{{ $title }}</h6>
        @if($count !== null)<span class="badge rounded-pill vt-count {{ $alert && $count ? 'text-bg-danger' : 'text-bg-light' }}">{{ $count }}</span>@endif
        @if($collapsible)<span class="badge rounded-pill vt-todo d-none"></span><span class="badge rounded-pill vt-special-badge d-none"></span>@endif
        @if($note || isset($actions))
            <div class="ms-auto d-flex align-items-center gap-2 small text-white-50">{{ $note }}{{ $actions ?? '' }}</div>
        @endif
    </div>
    <div class="card-body {{ $bodyClass }}">{{ $slot }}</div>
</div>
