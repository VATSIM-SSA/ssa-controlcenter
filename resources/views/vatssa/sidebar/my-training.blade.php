{{-- VATSSA: the student's own training page. --}}
@if(\App\Services\VatssaTheoryStage::on() && Auth::user()->hasActiveTrainings(true))
    <x-sidebar.item :href="route('vatssa.my-training')" icon="fa-route" title="My training" :active="Route::is('vatssa.my-training')" />
@endif
