{{-- VATSSA: one terminal query's actions as small tags. Needs $query with actions loaded. --}}
@foreach($query->actions as $action)
    @php($spec = \App\Services\VatssaTerminal::ACTIONS[$action->type] ?? ['label' => $action->type, 'used' => true])
    <span class="badge {{ $spec['used'] ? 'bg-light text-dark border' : 'bg-warning text-dark' }}" @if($action->note) title="{{ $action->note }}" @endif>
        {{ $spec['label'] }}@if($action->comment_code) {{ $action->comment_code }}@elseif($action->comment_text) (own wording)@endif
        @if($action->from_value || $action->to_value) {{ $action->from_value }} → {{ $action->to_value }}@endif
        @if($action->fast_track) · fast track @endif
    </span>
@endforeach
