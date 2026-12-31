@php
    $units = static fn (int $value): string => $completed ? number_format($value, 0, ',', '.').' unit' : '—';
@endphp
<span class="block text-sm wrap-anywhere text-gray-500 dark:text-gray-400">{{ $fileName }}</span>
<span class="allocation-overview" role="group" aria-label="Total seluruh file">
    <span>
        <strong>{{ $companies }} badan usaha</strong>
        <span @class(['sr-only' => $completed === $companies])>{{ $completed }} selesai{{ $companies > $completed ? ' · '.($companies - $completed).' menunggu' : '' }}</span>
    </span>
    <span>
        <span>Transfer</span>
        <strong>{{ $units($transfer) }}</strong>
        @if ($completed)
            <span>({{ number_format($suggestions, 0, ',', '.') }} saran)</span>
        @endif
    </span>
    <span>
        <span>PO awal</span>
        <strong>{{ $units($before) }}</strong>
    </span>
    <span>
        <span>Sisa PO</span>
        <strong>{{ $units($after) }}</strong>
        @if ($before > $after)
            <span>Turun {{ round(100 * ($before - $after) / $before) }}%</span>
        @endif
    </span>
</span>
