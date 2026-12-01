@php
    /** @var \App\Models\TrackingOrderRevision $revision */
    $changes = $revision->field_changes ?? [];
    $extraction = $revision->extraction ?? [];
    $confidenceLabels = ['high' => 'Jelas', 'medium' => 'Agak kabur', 'low' => 'Tidak jelas'];
@endphp

<div class="space-y-4 text-sm">
    <div class="flex flex-wrap gap-x-6 gap-y-1 text-xs text-gray-500 dark:text-gray-400">
        <span>{{ $revision->created_at?->translatedFormat('d M Y H:i') }}</span>
        <span>Oleh: {{ $revision->user?->name ?? 'Sistem' }}</span>
        @if ($revision->provider)
            <span>AI: {{ $revision->provider }} · {{ $revision->model }}</span>
        @endif
    </div>

    @if ($revision->error_message)
        <div class="rounded-lg bg-danger-50 px-4 py-3 text-danger-700 ring-1 ring-danger-600/20 dark:bg-danger-400/10 dark:text-danger-400">
            {{ $revision->error_message }}
        </div>
    @endif

    @if ($changes !== [])
        <div class="overflow-x-auto rounded-xl ring-1 ring-gray-950/5 dark:ring-white/10">
            <table class="w-full divide-y divide-gray-200 dark:divide-white/5">
                <thead class="bg-gray-50 dark:bg-white/5">
                    <tr class="text-xs text-gray-500 dark:text-gray-400">
                        <th class="px-4 py-2.5 text-start font-medium">Kolom</th>
                        <th class="px-4 py-2.5 text-start font-medium">Sebelum</th>
                        <th class="px-4 py-2.5 text-start font-medium">Sesudah</th>
                        @if (in_array($revision->source, \App\Models\TrackingOrderRevision::REPAIR_SOURCES, true))
                            <th class="px-4 py-2.5 text-start font-medium">Terbaca di foto</th>
                        @endif
                        <th class="px-4 py-2.5 text-start font-medium">Keterangan</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 text-gray-700 dark:divide-white/5 dark:text-gray-300">
                    @foreach ($changes as $change)
                        <tr @class(['bg-success-50/60 dark:bg-success-400/5' => $change['applied'] ?? false])>
                            <td class="px-4 py-2.5 font-medium text-gray-950 dark:text-white">{{ $change['label'] }}</td>
                            <td class="px-4 py-2.5">
                                <span @class(['line-through text-gray-400 dark:text-gray-500' => $change['applied'] ?? false])>{{ $change['old_display'] ?? '-' }}</span>
                            </td>
                            <td class="px-4 py-2.5">
                                @if ($change['applied'] ?? false)
                                    <span class="font-semibold text-success-700 dark:text-success-400">{{ $change['new_display'] ?? '-' }}</span>
                                @else
                                    <span class="text-gray-500 dark:text-gray-400">{{ $change['old_display'] ?? '-' }}</span>
                                @endif
                            </td>
                            @if (in_array($revision->source, \App\Models\TrackingOrderRevision::REPAIR_SOURCES, true))
                                <td class="px-4 py-2.5">
                                    {{ $change['read'] ?? '-' }}
                                    @if (isset($change['confidence']))
                                        <span class="ms-1 text-xs text-gray-400 dark:text-gray-500">({{ $confidenceLabels[$change['confidence']] ?? $change['confidence'] }})</span>
                                    @endif
                                </td>
                            @endif
                            <td class="px-4 py-2.5 text-xs">
                                {{ $change['reason'] ?? '' }}
                                @if (filled($change['shipment_display'] ?? null))
                                    <div class="mt-1 text-gray-500 dark:text-gray-400">Data pengiriman: {{ $change['shipment_display'] }}</div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if (($extraction['no_sj_alternatives'] ?? []) !== [] || filled($extraction['notes'] ?? null))
        <div class="space-y-1 text-xs text-gray-500 dark:text-gray-400">
            @if (($extraction['no_sj_alternatives'] ?? []) !== [])
                <p>Kemungkinan bacaan lain No SJ: {{ implode(', ', $extraction['no_sj_alternatives']) }}</p>
            @endif
            @if (filled($extraction['notes'] ?? null))
                <p>Catatan AI: {{ $extraction['notes'] }}</p>
            @endif
        </div>
    @endif
</div>
