{{-- VATSSA: one action, one dialog. A heading, what will happen, the form, one coloured confirm button.
     Submitting locks that button for ten seconds, so a double click sends it once. It unlocks by itself
     in case the browser comes back to this page; the server also handles a repeat. --}}
@props(['id', 'title', 'description' => null, 'action', 'icon' => 'fa-circle-info', 'tone' => '#0197b0', 'submit' => 'Confirm', 'submitClass' => 'btn-primary'])
<div class="modal fade vt-modal text-start" id="{{ $id }}" tabindex="-1" aria-labelledby="{{ $id }}Label" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" action="{{ $action }}" onsubmit="var b = this.querySelector('.modal-footer [type=submit]'); b.disabled = true; setTimeout(function () { b.disabled = false; }, 10000);">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title" id="{{ $id }}Label" style="--vt-tone: {{ $tone }}"><span class="icon"><i class="fas {{ $icon }}"></i></span>{{ $title }}</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    @if($description)<p class="modal-desc">{{ $description }}</p>@endif
                    {{ $slot }}
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn {{ $submitClass }}">{{ $submit }}</button>
                </div>
            </form>
        </div>
    </div>
</div>
