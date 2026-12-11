{{-- VATSSA: on the create and edit forms, grey out the training types this member cannot have and say why
     (VatssaTrainingRules). The server refuses them anyway; this is so staff never have to guess.
     Pass $vtCid for a fixed member (edit); without it the Student field (#student) is read. Inside a Vue root
     (create) include it twice: $vtPart 'div' in the form, 'js' outside, because Vue drops script tags. --}}
@if(($vtPart ?? 'both') !== 'js')
<div class="alert alert-secondary small mt-2 mb-3" id="vtTypeHelp" style="display: none"></div>
@endif
@if(($vtPart ?? 'both') !== 'div')
<script>
(function () {
    var url = @json(url('/vatssa/training-options')), fixed = @json($vtCid ?? null), last = null;
    var names = @json(collect(\App\Http\Controllers\TrainingController::$types)->map(fn ($t) => $t['text']));
    function apply(cid) {
        var select = document.getElementById('typeSelect'), help = document.getElementById('vtTypeHelp');
        if (!select || !cid || cid === last) { return; }
        last = cid;
        fetch(url + '/' + encodeURIComponent(cid), { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (opts) {
                if (!opts) { help.style.display = 'none'; return; }
                var lines = [];
                Array.prototype.forEach.call(select.options, function (o) {
                    var info = opts[o.value];
                    if (!info) { return; }
                    o.disabled = !info.ok && !o.selected;
                    o.textContent = names[o.value] + (info.ok ? (info.rating ? ' (' + info.rating + ')' : '') : ' (not possible)');
                    lines.push((info.ok ? '<i class="fas fa-check text-success me-1"></i><strong>' : '<i class="fas fa-ban text-danger me-1"></i><strong>')
                        + names[o.value] + '</strong>' + (info.ok ? (info.rating ? ': ' + info.rating : '') : ': ' + info.why.replace(/[<>&]/g, '')));
                });
                help.innerHTML = '<div class="fw-semibold mb-1">What this member can have</div>' + lines.join('<br>');
                help.style.display = '';
            });
    }
    document.addEventListener('DOMContentLoaded', function () {
        if (fixed) { apply(String(fixed)); return; }
        var input = document.getElementById('student');
        if (!input) { return; }
        var go = function () { var v = (input.value || '').trim(); if (/^\d{3,}$/.test(v)) { apply(v); } };
        input.addEventListener('change', go);
        input.addEventListener('input', go);
        go();
    });
})();
</script>
@endif
