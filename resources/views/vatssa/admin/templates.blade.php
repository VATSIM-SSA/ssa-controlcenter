@extends('layouts.app')

@section('title', 'Email templates')

@section('content')
@include('vatssa.theory._style')
@php
    $selected = request('t', $rows->keys()->first());
    $current = $rows->get($selected) ?? $rows->first();
    $sample = [
        'first_name' => 'Thandi', 'student' => 'Thandi Mokoena', 'type' => 'standard', 'rating' => 'S2', 'area' => 'Southern Africa', 'course_link' => 'https://training.vatssa.com/course/view.php?id=12',
        'platform_link' => 'https://training.vatssa.com', 'wait' => 'about 3 weeks', 'mentor' => 'Pieter van Wyk', 'reason' => 'Exams at school',
        'pause_until' => now()->addWeeks(2)->toEuropeanDate(), 'attempts' => '1', 'exam' => 'S2',
        'moodle_step' => \App\Services\VatssaMessageTemplates::MOODLE_STEP_ACCOUNT,
    ];
@endphp

@if(! $automation && ! $currentArea)
    <div class="vt-callout warn mb-4"><i class="fas fa-power-off"></i><div><strong>Theory automation is off.</strong> None of these emails is sent until <code>VATSSA_THEORY_AUTOMATION</code> is turned on.</div></div>
@endif

@if($canEmails && $areas->isNotEmpty())
    <ul class="nav nav-pills mb-3">
        <li class="nav-item"><a class="nav-link {{ $currentArea ? '' : 'active' }}" href="{{ route('vatssa.admin.templates') }}"><i class="fas fa-envelope-open-text me-1"></i> Emails</a></li>
        <li class="nav-item"><a class="nav-link {{ $currentArea ? 'active' : '' }}" href="{{ route('vatssa.admin.templates', ['area' => $areas->first()->id]) }}"><i class="fas fa-map-location-dot me-1"></i> Extra text per area</a></li>
    </ul>
@endif

<div class="row">
    <div class="col-xl-3 col-lg-4">
        @if($canEmails && ! $currentArea)
        <div class="card shadow mb-4">
            <div class="card-header bg-primary py-3"><h6 class="m-0 fw-bold text-white"><i class="fas fa-envelope-open-text me-1"></i> Emails</h6></div>
            <div class="list-group list-group-flush">
                @foreach($rows as $key => $row)
                    <a href="{{ route('vatssa.admin.templates', ['t' => $key]) }}" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center {{ $key === $current['key'] ? 'active' : '' }}">
                        <span class="small">{{ $row['label'] }}</span>
                        @if($row['customised'])<span class="vt-pill warn" style="background: var(--bs-body-bg)">Edited</span>@else<span class="vt-pill passed" style="background: var(--bs-body-bg)">Default</span>@endif
                    </a>
                @endforeach
            </div>
        </div>

        <div class="card shadow mb-4">
            <div class="card-header bg-primary py-3"><h6 class="m-0 fw-bold text-white"><i class="fas fa-reply me-1"></i> Reply-To</h6></div>
            <div class="card-body">
                <form method="POST" action="{{ route('vatssa.admin.templates.save') }}">@csrf
                    <input type="email" name="reply_to" class="form-control form-control-sm mb-2" value="{{ $replyTo }}" required>
                    <button class="btn btn-sm btn-primary w-100">Save</button>
                </form>
                <p class="form-text mb-0">Used when the training's area has no contact email of its own.</p>
            </div>
        </div>
        @endif

        @if($currentArea)
        <div class="card shadow mb-4">
            <div class="card-header bg-primary py-3"><h6 class="m-0 fw-bold text-white"><i class="fas fa-map-location-dot me-1"></i> Extra text per area</h6></div>
            <div class="list-group list-group-flush">
                @foreach($areas as $area)
                    @php($set = collect(\App\Services\VatssaMessageTemplates::AREA_FIELDS)->filter(fn ($f) => filled($area->{$f}))->count())
                    <a href="{{ route('vatssa.admin.templates', ['area' => $area->id]) }}" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center {{ $currentArea?->is($area) ? 'active' : '' }}">
                        <span class="small">{{ $area->name }}</span>
                        @if($set)<span class="vt-pill warn" style="background: var(--bs-body-bg)">{{ $set }} of 3</span>@else<span class="vt-pill muted" style="background: var(--bs-body-bg)">None</span>@endif
                    </a>
                @endforeach
            </div>
        </div>
        @endif
    </div>

    <div class="col-xl-9 col-lg-8">
        @if($currentArea)
        <form method="POST" action="{{ route('vatssa.admin.templates.area') }}">@csrf
            <input type="hidden" name="area" value="{{ $currentArea->id }}">
            <div class="card shadow mb-4">
                <div class="card-header bg-primary py-3"><h6 class="m-0 fw-bold text-white"><i class="fas fa-map-location-dot me-1"></i> Extra text for {{ $currentArea->name }}</h6></div>
                <div class="card-body">
                    <p class="mb-3">Added at the end of these emails, for students in {{ $currentArea->name }} only. Leave a box empty to add nothing. A blank line starts a new paragraph.</p>
                    @foreach([
                        'template_newreq' => ['Request received', 'The first email after a training request.'],
                        'template_newmentor' => ['Mentor assigned', 'When a mentor is assigned and the training starts.'],
                        'template_pretraining' => ['Theory complete, and Theory already passed', 'When the student goes on the waiting list for a mentor.'],
                    ] as $field => [$title, $when])
                        <label class="form-label fw-semibold mb-0" for="vt_{{ $field }}">Under "{{ $title }}"</label>
                        <div class="small vt-muted mb-1">{{ $when }}</div>
                        <textarea name="{{ $field }}" id="vt_{{ $field }}" class="form-control mb-3 @error($field) is-invalid @enderror" rows="4" maxlength="5000">{{ old($field, $currentArea->{$field}) }}</textarea>
                    @endforeach
                    <button class="btn btn-primary"><i class="fas fa-floppy-disk"></i> Save</button>
                </div>
            </div>
        </form>
        @else
        <form method="POST" action="{{ route('vatssa.admin.templates.save') }}" id="vtTemplateForm">@csrf
            <input type="hidden" name="key" value="{{ $current['key'] }}">
            <div class="row">
                <div class="col-xl-6">
                    <div class="card shadow mb-4">
                        <div class="card-header bg-primary py-3 d-flex justify-content-between align-items-center">
                            <h6 class="m-0 fw-bold text-white"><i class="fas fa-pen me-1"></i> {{ $current['label'] }}</h6>
                            @unless($current['customised'])<span class="vt-pill passed" style="background: var(--bs-body-bg)">Default</span>@endunless
                        </div>
                        <div class="card-body">
                            <label class="form-label fw-semibold" for="vtSubject">Subject</label>
                            <input type="text" name="subject" id="vtSubject" class="form-control mb-3" value="{{ $current['subject'] }}" maxlength="150" required>
                            <label class="form-label fw-semibold" for="vtBody">Text</label>
                            <textarea name="body" id="vtBody" class="form-control mb-2 font-monospace" rows="12" maxlength="5000" required style="font-size: .85rem">{{ $current['body'] }}</textarea>
                            <div class="small vt-muted mb-2">Click a placeholder to put it where the cursor is. A blank line starts a new paragraph.</div>
                            <div class="mb-3">
                                @foreach(array_keys($sample) as $name)<button type="button" class="vt-chip" data-insert="{{ '{' . $name . '}' }}">{{ '{' . $name . '}' }}</button>@endforeach
                            </div>
                            <div class="d-flex gap-2">
                                <button class="btn btn-primary"><i class="fas fa-floppy-disk"></i> Save</button>
                                @if($current['customised'])<button class="btn btn-outline-secondary" name="reset" value="1" onclick="return confirm('Go back to the default text?')"><i class="fas fa-rotate-left"></i> Reset to default</button>@endif
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-xl-6">
                    <div class="card shadow mb-4 vt-sticky">
                        <div class="card-header bg-primary py-3"><h6 class="m-0 fw-bold text-white"><i class="fas fa-eye me-1"></i> Preview</h6></div>
                        <div class="card-body">
                            <div class="small vt-muted mb-1">Subject</div>
                            <div class="fw-semibold mb-3" id="vtPreviewSubject"></div>
                            <div class="vt-preview" id="vtPreviewBody"></div>
                            <p class="small vt-muted mt-2 mb-0">Sample values. The real email also has the greeting, the VATSSA layout and the contact line.</p>
                        </div>
                    </div>
                </div>
            </div>
        </form>
        @endif
    </div>
</div>
@endsection

@section('js')
<script>
(function () {
    var sample = @json($sample), body = document.getElementById('vtBody'), subject = document.getElementById('vtSubject');
    if (!body) { return; }
    function fill(text) {
        for (var i = 0; i < 2; i++) { text = text.replace(/\{([a-z_]+)\}/g, function (m, k) { return sample.hasOwnProperty(k) ? sample[k] : m; }); }
        return text;
    }
    function esc(t) { return t.replace(/[&<>"]/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]; }); }
    function render() {
        document.getElementById('vtPreviewSubject').textContent = fill(subject.value);
        document.getElementById('vtPreviewBody').innerHTML = '<p>Hello ' + esc(sample.first_name) + ',</p>' + fill(body.value).split(/\n\s*\n/).filter(function (p) { return p.trim(); })
            .map(function (p) { return '<p>' + esc(p.trim()).replace(/(https?:\/\/[^\s<]+)/g, '<a href="#">$1</a>') + '</p>'; }).join('');
    }
    document.querySelectorAll('[data-insert]').forEach(function (chip) {
        chip.addEventListener('click', function () {
            var s = body.selectionStart || body.value.length, e = body.selectionEnd || s;
            body.value = body.value.slice(0, s) + chip.dataset.insert + body.value.slice(e);
            body.focus(); body.selectionStart = body.selectionEnd = s + chip.dataset.insert.length;
            render();
        });
    });
    body.addEventListener('input', render); subject.addEventListener('input', render);
    render();
})();
</script>
@endsection
