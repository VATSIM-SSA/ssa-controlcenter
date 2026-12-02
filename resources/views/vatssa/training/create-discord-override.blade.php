{{-- VATSSA: Discord and the hour requirement are checked when staff create a training, and Moodle enrolment follows.
     Only training.override may override any of them, with a reason: each is a switch, and its reason shows (and is required) only while it is on.
     Inside a Vue root, which drops script and style tags: hence the inline handler, and v-pre so Vue leaves the
     typed reasons alone. The server checks the permission and the reason again. --}}
@if(Auth::user()->hasPermission('training.override'))
    @php
        $coRows = ['discordOverride' => ['fab fa-discord', 'Not on Discord', 'Create it even if the member is not on the VATSSA Discord.', 'For example: joins this week']];
        if (\App\Services\VatssaTheoryStage::on()) {
            $coRows['moodleOverride'] = ['fas fa-school-circle-xmark', 'No Moodle', 'No Moodle account or enrolment needed. The theory still needs an override or Not required.', 'For example: cannot use the training platform'];
            $coRows['hoursOverride'] = ['fas fa-clock', 'Too few hours', 'Create it even if the member has fewer hours than needed. Standard and Fast-track only.', 'For example: hours from another network'];
        }
    @endphp
    <fieldset class="mb-4" v-pre>
        <legend class="form-label fs-6 mb-1">Overrides</legend>
        <p class="text-muted small mb-2">Leave these off unless the member needs one. The reason is kept on the training.</p>
        <div class="border rounded">
            @foreach($coRows as $coName => [$coIcon, $coTitle, $coHelp, $coExample])
                <div class="p-3 {{ $loop->first ? '' : 'border-top' }}">
                    <div class="d-flex align-items-start gap-3">
                        <i class="{{ $coIcon }} fa-fw text-muted mt-1" aria-hidden="true"></i>
                        <label class="flex-grow-1" for="{{ $coName }}">
                            <span class="d-block fw-semibold">{{ $coTitle }}</span>
                            <span class="d-block small text-muted" id="{{ $coName }}Help">{{ $coHelp }}</span>
                        </label>
                        <div class="form-check form-switch m-0">
                            <input type="checkbox" role="switch" class="form-check-input" id="{{ $coName }}" name="{{ $coName }}" value="1" aria-describedby="{{ $coName }}Help" @checked(old($coName))
                                onchange="var r = document.getElementById(this.id + 'Reason'); r.required = this.checked; r.parentElement.hidden = !this.checked; if (this.checked) { r.focus(); }">
                        </div>
                    </div>
                    <div class="mt-3" @if(! old($coName)) hidden @endif>
                        <label class="form-label small fw-semibold mb-1" for="{{ $coName }}Reason">Reason</label>
                        <input type="text" class="form-control form-control-sm" id="{{ $coName }}Reason" name="{{ $coName }}Reason" minlength="3" maxlength="500"
                            value="{{ old($coName . 'Reason') }}" placeholder="{{ $coExample }}" @required(old($coName))>
                    </div>
                </div>
            @endforeach
        </div>
    </fieldset>
@else
    <p class="text-muted small">The member must be on the VATSSA Discord. Moodle enrolment happens automatically.</p>
@endif
