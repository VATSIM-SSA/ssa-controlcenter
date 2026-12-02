{{-- VATSSA: the last five queue-date changes of a training, under the dialogs that change it. --}}
@php $qhRows = \App\Models\VatssaQueueDateChange::where('training_id', $training->id)->with('changedBy')->latest('id')->limit(5)->get(); @endphp
@if($qhRows->isNotEmpty())
    <div class="vt-section-title mt-3">Earlier changes</div>
    <ul class="list-unstyled small mb-0">
        @foreach($qhRows as $h)<li>{{ $h->old_date?->toEuropeanDate() ?? 'none' }} → {{ $h->new_date?->toEuropeanDate() }} <span class="vt-muted">by {{ $h->changedBy?->name }}: {{ $h->reason }}</span></li>@endforeach
    </ul>
@endif
