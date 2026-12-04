{{-- VATSSA: one tab per pipeline (VatssaPipelines::ALL) plus All. Pass $counts (pipeline => count), optionally
     $needs (pipeline => trainings on the priority list) and $actions (pipeline => open requests): either one shows a dot, with the numbers on hover. The choice is remembered in this browser and shared
     by every page with these tabs. Pages filter their rows with window.vtPipelineTabs(onChange), which returns the
     current pipeline ('' for All) and calls onChange whenever it changes. --}}
{{-- Option A (Daniël, 4 Dec): one segmented control; the selected pipeline is solid teal, every count grey.
     What needs doing (priority list, actions) is in the tooltip. --}}
<div class="vt-seg mb-3" id="vtPipes" role="tablist">
    <button type="button" class="active" data-group="">All <i>{{ array_sum($counts) }}</i></button>
    @foreach(\App\Services\VatssaPipelines::ALL as $ptGroup)
        @php
            $ptWhy = implode(', ', array_filter([
                ($needs[$ptGroup] ?? 0) ? $needs[$ptGroup] . ' on the priority list' : null,
                ($actions[$ptGroup] ?? 0) ? $actions[$ptGroup] . ' action needed' : null,
            ]));
        @endphp
        <button type="button" data-group="{{ $ptGroup }}" @if($ptWhy) title="{{ $ptWhy }}" @endif>{{ $ptGroup }} <i>{{ $counts[$ptGroup] ?? 0 }}</i>@if($ptWhy)<span class="visually-hidden">{{ $ptWhy }}</span>@endif</button>
    @endforeach
</div>
@once
<script>
window.vtPipelineTabs = function (onChange) {
    var KEY = 'vatssa.openRequests.pipeline', group = '';
    var buttons = document.querySelectorAll('#vtPipes [data-group]');
    try { group = localStorage.getItem(KEY) || ''; } catch (e) {}
    if (group && !document.querySelector('#vtPipes [data-group="' + CSS.escape(group) + '"]')) { group = ''; }
    function paint() { buttons.forEach(function (b) { b.classList.toggle('active', b.dataset.group === group); }); }
    buttons.forEach(function (b) {
        b.addEventListener('click', function () {
            group = b.dataset.group;
            try { localStorage.setItem(KEY, group); } catch (e) {}
            paint();
            onChange(group);
        });
    });
    paint();
    return group;
};
</script>
@endonce
