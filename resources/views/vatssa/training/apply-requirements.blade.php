{{-- VATSSA: Discord membership is checked, not ticked. Moodle is no requirement: enrolment is automatic. --}}
@php $vatssaDiscord = app(\App\Services\VatssaDiscordGate::class)->status(Auth::id()); @endphp
@if(in_array($vatssaDiscord, ['not_on', 'left'], true))
    @php $vatssaTrainingMail = \anlutro\LaravelSettings\Facade::get('vatssaReplyTo') ?: config('vatssa.reply_to_default'); @endphp
    <div class="alert alert-warning">
        <strong>Join the <a href="{{ Setting::get('linkDiscord') }}" target="_blank">VATSSA Discord</a> first.</strong> Mentoring and exams happen there, and it is how this form works: an application without it is refused.
        <div class="mt-1 small">Cannot use Discord? Email the training department at <a href="mailto:{{ $vatssaTrainingMail }}">{{ $vatssaTrainingMail }}</a> and we will make another plan with you.</div>
    </div>
@endif
@if(\App\Services\VatssaTheoryStage::on())
    @php
        $vatssaMe = Auth::user();
        $vatssaRating = $vatssaMe->rating instanceof \App\Helpers\VatsimRating ? $vatssaMe->rating : \App\Helpers\VatsimRating::tryFrom((int) $vatssaMe->rating);
    @endphp
    @if(! $vatssaMe->isMember())
        <div class="alert alert-warning">
            <strong>This form is for VATSSA members.</strong> If you control in another division and want to control here, you need a Familiarisation training: <a href="{{ Setting::get('linkContact') }}" target="_blank">contact the training staff</a>.
        </div>
    @elseif($vatssaRating && $vatssaRating->isGreaterThanOrEqual(\App\Helpers\VatsimRating::S1) && ! $vatssaMe->isAtcActive())
        <div class="alert alert-warning">
            <strong>You are not active on the roster.</strong> Before training for a higher rating you need a Refresh training for your {{ $vatssaRating->name }}: <a href="{{ Setting::get('linkContact') }}" target="_blank">contact the training staff</a>.
        </div>
    @endif
@endif
<p class="text-muted small">After you apply, we enrol you in the theory course on our @if(Setting::get('linkMoodle'))<a href="{{ Setting::get('linkMoodle') }}" target="_blank">Training Platform</a>@else<span>Training Platform</span>@endif automatically. If you have never logged in there, the first email tells you how.</p>
