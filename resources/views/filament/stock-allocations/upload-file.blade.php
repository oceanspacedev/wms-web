@php($record = $getRecord())
<span class="allocation-file" title="{{ $record->file_name ?: $record->name }}">
    <span class="grid min-w-0 gap-1">
        <span class="line-clamp-2 font-semibold text-gray-950 dark:text-white">{{ $record->name }}</span>
        <span class="text-xs leading-4 text-gray-500 dark:text-gray-400">
            {{ $record->created_at?->translatedFormat('d M Y') }} · {{ $record->created_at?->format('H:i') }}
            @if ($record->direct_transfer)
                · Antar gudang
            @endif
        </span>
    </span>
</span>
