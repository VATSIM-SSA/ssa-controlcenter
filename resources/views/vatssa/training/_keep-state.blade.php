{{-- VATSSA: upstream's details form saves status, pause and mentors at once; a dialog that changes one sends the others as they are,
     and what the page was opened on, so an old page is refused (VatssaTheoryStage::pageState). --}}
<input type="hidden" name="vt_state" value="{{ \App\Services\VatssaTheoryStage::pageState($training) }}">
@if($withMentors ?? true)
    @foreach($training->mentors as $m)<input type="hidden" name="mentors[]" value="{{ $m->id }}">@endforeach
@endif
@if($training->paused_at)<input type="hidden" name="paused_at" value="on">@endif
