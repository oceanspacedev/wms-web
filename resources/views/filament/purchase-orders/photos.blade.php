@php
    $record = $getRecord();
    $photos = $record ? \App\Filament\Resources\PurchaseOrders\PurchaseOrderResource::photos($record) : [];
    $isCompact = (bool) ($compact ?? false);
@endphp

@if ($isCompact)
    @php $photo = $photos['foto_penerimaan'] ?? null; @endphp
    @if ($photo && $photo['url'])
        <a href="{{ $photo['url'] }}" target="_blank"><img src="{{ $photo['url'] }}" alt="{{ $photo['label'] }}" loading="lazy" class="h-10 w-10 rounded-lg object-cover ring-1 ring-gray-200 transition hover:opacity-85 dark:ring-white/10" data-po-photo data-label="{{ $photo['label'] }}" /></a>
    @else
        <span class="text-xs text-gray-400 dark:text-gray-500">–</span>
    @endif
@else
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
        @foreach ($photos as $field => $photo)
            @php
                $emptyText = $field === 'foto_resi' ? 'Tidak ada resi' : 'Tidak ada lampiran';
            @endphp
            <div class="flex flex-col gap-2">
                <span class="text-sm font-medium text-gray-950 dark:text-white">{{ $photo['label'] }}</span>
                @if ($photo['url'])
                    <div class="overflow-hidden rounded-lg border border-gray-200 bg-gray-50 dark:border-white/10 dark:bg-white/5">
                        <a href="{{ $photo['url'] }}" target="_blank"><img src="{{ $photo['url'] }}" alt="{{ $photo['label'] }}" loading="lazy" class="aspect-[4/3] w-full object-cover transition hover:opacity-90" data-po-photo data-label="{{ $photo['label'] }}" /></a>
                    </div>
                @else
                    <div class="flex aspect-[4/3] items-center justify-center rounded-lg border border-dashed border-gray-200 bg-gray-50 text-xs text-gray-400 dark:border-white/10 dark:bg-white/5 dark:text-gray-500">
                        {{ $emptyText }}
                    </div>
                @endif
            </div>
        @endforeach
    </div>
@endif
