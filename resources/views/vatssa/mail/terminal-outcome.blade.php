@component('mail::message')

@if($firstName)
# Hi {{ $firstName }},
@else
# Hello,
@endif

@foreach ($textLines as $line)
{{ $line }}

@endforeach

@endcomponent
