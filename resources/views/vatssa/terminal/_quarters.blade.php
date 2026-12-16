{{-- VATSSA: one quarter table. $rows = label => [1 => n, 2 => n, 3 => n, 4 => n]. $total: add a Σ column and row;
     $notSummed: labels whose Σ is the last known value, not a sum (a head count). Zero shows as a dash; quarters
     still to come are dimmed. Needs $quarter (the current quarter of the year shown). --}}
@php($notSummed = $notSummed ?? [])
@php($sumRow = $sumRow ?? false)
<div class="table-responsive"><table class="table vt-table tl-q mb-0">
    <thead class="table-light"><tr><th></th>@foreach([1, 2, 3, 4] as $q)<th class="{{ $q > $quarter ? 'later' : '' }} {{ $q === $quarter ? 'now' : '' }}">Q{{ $q }}</th>@endforeach<th class="sum">&Sigma;</th></tr></thead>
    <tbody>
    @foreach($rows as $label => $values)
        @php($sum = in_array($label, $notSummed, true) ? collect($values)->filter(fn ($v) => $v !== null)->last() : array_sum($values))
        <tr class="{{ in_array($label, $sub ?? [], true) ? 'subrow' : '' }}">
            <th scope="row">{{ $label }}</th>
            @foreach([1, 2, 3, 4] as $q)
                <td class="{{ $q > $quarter ? 'later' : '' }} {{ $q === $quarter ? 'now' : '' }} {{ in_array($label, $alert ?? [], true) && $values[$q] ? 'alert' : '' }}">{{ $values[$q] ?: ($values[$q] === null ? '' : '-') }}</td>
            @endforeach
            <td class="sum {{ in_array($label, $alert ?? [], true) && $sum ? 'alert' : '' }}">{{ $sum ?: '-' }}</td>
        </tr>
    @endforeach
    @if($sumRow)
        <tr class="sumrow"><th scope="row">&Sigma;</th>
            @foreach([1, 2, 3, 4] as $q)<td class="{{ $q > $quarter ? 'later' : '' }}">{{ collect($rows)->sum(fn ($v) => $v[$q]) ?: '-' }}</td>@endforeach
            <td class="sum">{{ collect($rows)->sum(fn ($v) => array_sum($v)) ?: '-' }}</td></tr>
    @endif
    </tbody>
</table></div>
