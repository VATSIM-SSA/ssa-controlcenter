@extends('layouts.app')

@section('title', 'My training')

@section('content')
@include('vatssa.theory._style')
{{-- VATSSA: with an open training, My training goes straight to its training page (4 Dec), which shows the steps
     and the emails at the top. This page is left for a member with no open training. --}}
@if($passedToday)
    {{-- On the day of a passed practical exam (Daniël, 2 Dec). --}}
    <div class="vt-callout mb-4"><i class="fas fa-trophy"></i><div><strong>Congratulations, you passed.</strong><br>
        <span class="small">Your new rating is being processed at VATSIM: do not log on with it until VATSIM emails you, which can take up to 48 hours.@if((int) $passedToday->type === \App\Services\VatssaTrainingRules::STANDARD) You can apply for your next rating 7 days after this training was completed.@endif</span></div></div>
@endif
<div class="card shadow mb-4"><div class="card-body text-center py-5">
    <i class="fas fa-route fa-2x mb-3 vt-muted"></i>
    <h5>You have no open training</h5>
    <p class="vt-muted mb-3">Apply from the dashboard. Join the VATSSA Discord first: mentoring and exams happen there.</p>
    <a href="{{ route('dashboard') }}" class="btn btn-primary">Go to the dashboard</a>
</div></div>
@endsection
