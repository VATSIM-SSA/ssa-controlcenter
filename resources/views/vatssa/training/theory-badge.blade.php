{{-- VATSSA: theory state, shown where upstream showed the pre-training tick. --}}
@php($vatssaMeta = \App\Models\VatssaTrainingMeta::peek($training))
@if(! \App\Services\VatssaTheoryStage::on())
    @if($training->theory_completed)
        <span class="badge text-bg-success ms-1 vatssa-flag" title="Theory completed" aria-label="Theory completed" data-label="{{ ($short ?? false) ? 'Theory' : 'Theory completed' }}"><i class="fas fa-graduation-cap"></i></span>
    @endif
@elseif($vatssaMeta->theoryDone())
    @php($vatssaLabel = \App\Models\VatssaTrainingMeta::label($vatssaMeta->theory_state))
    {{-- Label drawn by CSS from data-label, so table filters that read the cell's text ignore it. --}}
    <span class="badge {{ $vatssaMeta->theory_state === 'passed' ? 'text-bg-success' : 'text-bg-info' }} ms-1 vatssa-flag" title="{{ $vatssaLabel }}" aria-label="{{ $vatssaLabel }}" data-label="{{ ($short ?? false) ? ($vatssaMeta->theory_state === 'passed' ? 'Theory' : ($vatssaMeta->theory_state === 'overridden' ? 'Overridden' : 'No theory')) : $vatssaLabel }}"><i class="fas fa-graduation-cap"></i></span>
@endif
@if(isset($training->vatssa_needs_mentor) && $training->vatssa_needs_mentor)
    <span class="badge text-bg-warning ms-1 vatssa-flag" title="Needs a new mentor" aria-label="Needs a new mentor" data-label="Needs mentor"><i class="fas fa-user-slash"></i></span>
@endif
{{-- VATSSA: the attention and stalled flags ride on this include, so upstream views need no new line. --}}
@unless(\App\Services\VatssaTheoryStage::on()) @include('vatssa.training.flag-badges') @endunless {{-- the flags are retired while the stage is on --}}
