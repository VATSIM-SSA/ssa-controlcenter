@component('mail::message')

# Hi {{ $firstName }},

@foreach ($textLines as $line)
{{ $line }}

@endforeach

@endcomponent
