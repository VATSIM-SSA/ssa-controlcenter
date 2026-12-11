{{-- VATSSA: a terminal query's reason with its decision. Needs $query. --}}
{{ \App\Services\VatssaTerminal::REASONS[$query->reason] ?? $query->reason }}
@if($query->reason === 'other' && $query->reason_other)<span class="text-muted">: {{ $query->reason_other }}</span>@endif
@if($label = \App\Services\VatssaTerminal::decisionLabel($query))
    <span class="badge {{ in_array($query->decision, ['approved', 'accepted'], true) ? 'bg-success' : 'bg-danger' }}">{{ $label }}</span>
@endif
@if($query->opened_in_error)<span class="badge bg-secondary">Opened in error</span>@endif
