@php
    $route = $getState();
    ['from' => $from, 'to' => $to] = $route;
    $hasCover = isset($route['fromCover'], $route['toCover']);
@endphp

<div class="text-sm whitespace-nowrap sm:px-3 sm:py-2.5" title="{{ $from }} → {{ $to }}{{ $hasCover ? ' · Ketahanan stok sebelum dan sesudah semua transfer yang tidak ditolak. Klik untuk lihat hitungan.' : '' }}">
    <span class="sr-only">
        Dari {{ $from }} ke {{ $to }}.
        @if (isset($route['fromStock']))
            Stok awal gudang pengirim {{ number_format($route['fromStock'], 0, ',', '.') }} unit.
        @endif
        @if ($hasCover)
            Ketahanan stok sebelum dan sesudah transfer. {{ $from }} {{ $route['fromCover'] }} · {{ $to }} {{ $route['toCover'] }}
        @endif
    </span>
    <div aria-hidden="true" class="grid grid-cols-[1fr_auto_1fr] items-center gap-x-4">
        <div class="grid min-w-24 gap-0.5">
            <span class="font-medium text-gray-950 dark:text-white">{{ $from }}</span>
            @if (isset($route['fromStock']))
                <span class="text-xs text-gray-500 dark:text-gray-400">Stok awal {{ number_format($route['fromStock'], 0, ',', '.') }} unit</span>
            @endif
            @if ($hasCover)
                <span class="text-xs text-gray-500 dark:text-gray-400">{{ $route['fromCover'] }}</span>
            @endif
        </div>
        <x-heroicon-m-arrow-right class="size-4 text-gray-400" />
        <div class="grid min-w-24 gap-0.5">
            <span class="font-medium text-gray-950 dark:text-white">{{ $to }}</span>
            @if ($hasCover)
                <span class="text-xs text-gray-500 dark:text-gray-400">{{ $route['toCover'] }}</span>
            @endif
        </div>
    </div>
</div>
