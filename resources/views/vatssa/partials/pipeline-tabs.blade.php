{{-- VATSSA: one tab per pipeline (VatssaPipelines::ALL) plus All. Pass $counts (pipeline => count), optionally
     $needs (pipeline => trainings on the priority list) and $actions (pipeline => open requests): either one shows a dot, with the numbers on hover. The choice is remembered in this browser and shared
     by every page with these tabs. Pages filter their rows with window.vtPipelineTabs(onChange), which returns the
     current pipeline ('' for All) and calls onChange whenever it changes. --}}
<ul class="nav nav-tabs vt-pipetabs mb-3" id="vtPipes">
    <li class="nav-item"><button type="button" class="nav-link active" data-group="">All <span class="count">{{ array_sum($counts) }}</span></button></li>
    @foreach(\App\Services\VatssaPipelines::ALL as $ptGroup)
        <li class="nav-item"><button type="button" class="nav-link" data-group="{{ $ptGroup }}">{{ $ptGroup }} <span class="count">{{ $counts[$ptGroup] ?? 0 }}</span>
            @php
                $ptWhy = implode(', ', array_filter([
                    ($needs[$ptGroup] ?? 0) ? $needs[$ptGroup] . ' on the priority list' : null,
                    ($actions[$ptGroup] ?? 0) ? $actions[$ptGroup] . ' action needed' : null,
                ]));
            @endphp
            @if($ptWhy)<span class="dot" title="{{ $ptWhy }}"><span class="visually-hidden">{{ $ptWhy }}</span></span>@endif</button></li>
    @endforeach
</ul>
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
