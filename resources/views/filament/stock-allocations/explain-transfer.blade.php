@php
    $statusBadge = match ($statusColor) {
        'success' => 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300',
        'danger' => 'bg-rose-50 text-rose-700 dark:bg-rose-500/15 dark:text-rose-300',
        'warning' => 'bg-amber-50 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300',
        'info' => 'bg-sky-50 text-sky-700 dark:bg-sky-500/15 dark:text-sky-300',
        default => 'bg-gray-100 text-gray-600 dark:bg-white/10 dark:text-gray-300',
    };

    $dotColor = fn (string $color): string => match ($color) {
        'success' => 'bg-emerald-500',
        'danger' => 'bg-rose-500',
        'warning' => 'bg-amber-500',
        'info' => 'bg-sky-500',
        default => 'bg-gray-400 dark:bg-gray-500',
    };

    $hasIncoming = $from && $to && ($from['incomingNote'] || $to['incomingNote']);
    $sameSalesLabel = $from && $to && $from['salesLabel'] === $to['salesLabel'];
@endphp

<div class="allocation-explanation space-y-4 text-sm">
    {{-- Ringkasan transfer --}}
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
            <div class="flex flex-wrap items-baseline gap-x-2 gap-y-0.5">
                <span class="text-lg font-semibold tracking-tight tabular-nums text-gray-950 dark:text-white">{{ $qtyLabel }}</span>
                @if ($suggestedDiffNote)
                    <span class="text-xs text-gray-500 dark:text-gray-400">({{ $suggestedDiffNote }})</span>
                @endif
                <span class="text-xs text-gray-400 dark:text-gray-500">·</span>
                <span class="text-xs text-gray-500 dark:text-gray-400">Target buffer {{ $targetDos }} hari</span>
            </div>
            @if (! empty($sourceInfo))
                <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ $sourceInfo }}</p>
            @endif
        </div>

        <div class="flex shrink-0 items-center gap-2">
            @if ($mutationNumber)
                <span class="font-mono text-xs text-gray-500 dark:text-gray-400">{{ $mutationNumber }}</span>
            @endif
            <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-medium {{ $statusBadge }}">
                <span class="size-1.5 rounded-full {{ $dotColor($statusColor) }}"></span>
                {{ $statusLabel }}
            </span>
        </div>
    </div>

    @if ($from && $to)
        {{-- Tabel perbandingan tunggal: Pengirim vs Penerima --}}
        <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-white/10">
            <table class="w-full table-fixed border-collapse text-xs">
                <thead class="border-b border-gray-200 bg-gray-50/80 dark:border-white/10 dark:bg-white/[0.03]">
                    <tr>
                        <th class="w-[38%] px-4 py-3 text-start align-bottom font-medium text-gray-500 dark:text-gray-400">
                            Rincian
                        </th>
                        <th class="w-[31%] px-4 py-3 text-end align-bottom font-normal">
                            <div class="text-[11px] text-gray-500 dark:text-gray-400">Pengirim</div>
                            <div class="mt-0.5 text-sm font-semibold text-gray-950 dark:text-white">{{ $from['name'] }}</div>
                        </th>
                        <th class="w-[31%] px-4 py-3 text-end align-bottom font-normal">
                            <div class="text-[11px] text-gray-500 dark:text-gray-400">Penerima</div>
                            <div class="mt-0.5 text-sm font-semibold text-gray-950 dark:text-white">{{ $to['name'] }}</div>
                        </th>
                    </tr>
                </thead>

                <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                    {{-- Sorotan utama: selisih terhadap target buffer --}}
                    <tr>
                        <td class="px-4 py-3 align-top text-gray-500 dark:text-gray-400">
                            <div class="font-medium text-gray-700 dark:text-gray-300">Selisih buffer</div>
                            <div class="mt-0.5 text-[11px] text-gray-400 dark:text-gray-500">Surplus / kebutuhan</div>
                        </td>
                        <td class="px-4 py-3 text-end align-top">
                            <div class="text-sm font-semibold tabular-nums text-emerald-600 dark:text-emerald-400">{{ $from['surplusQty'] }}</div>
                            <div class="mt-0.5 text-[11px] text-gray-500 dark:text-gray-400">{{ $from['badge'] }}</div>
                        </td>
                        <td class="px-4 py-3 text-end align-top">
                            <div class="text-sm font-semibold tabular-nums text-rose-600 dark:text-rose-400">{{ $to['needQty'] }}</div>
                            <div class="mt-0.5 text-[11px] text-gray-500 dark:text-gray-400">Butuh stok</div>
                        </td>
                    </tr>

                    <tr>
                        <td class="px-4 py-2.5 text-gray-500 dark:text-gray-400">Stok fisik</td>
                        <td class="px-4 py-2.5 text-end font-medium tabular-nums text-gray-950 dark:text-white">{{ $from['stock'] }}</td>
                        <td class="px-4 py-2.5 text-end font-medium tabular-nums text-gray-950 dark:text-white">{{ $to['stock'] }}</td>
                    </tr>

                    @if ($hasIncoming)
                        <tr>
                            <td class="px-4 py-2.5 text-gray-500 dark:text-gray-400">Stok di jalan</td>
                            <td class="px-4 py-2.5 text-end tabular-nums text-gray-500 dark:text-gray-400">{{ $from['incomingNote'] ?? '–' }}</td>
                            <td class="px-4 py-2.5 text-end font-medium tabular-nums text-gray-950 dark:text-white">{{ $to['incomingNote'] ?? '–' }}</td>
                        </tr>
                    @endif

                    <tr>
                        <td class="px-4 py-2.5 text-gray-500 dark:text-gray-400">
                            {{ $sameSalesLabel ? $from['salesLabel'] : 'Penjualan' }}
                        </td>
                        <td class="px-4 py-2.5 text-end font-medium tabular-nums text-gray-950 dark:text-white">
                            {{ $from['salesQty'] }}
                            @if (! $sameSalesLabel)
                                <span class="block text-[11px] font-normal text-gray-400">{{ $from['salesLabel'] }}</span>
                            @endif
                        </td>
                        <td class="px-4 py-2.5 text-end font-medium tabular-nums text-gray-950 dark:text-white">
                            {{ $to['salesQty'] }}
                            @if (! $sameSalesLabel)
                                <span class="block text-[11px] font-normal text-gray-400">{{ $to['salesLabel'] }}</span>
                            @endif
                        </td>
                    </tr>

                    <tr>
                        <td class="px-4 py-2.5 text-gray-500 dark:text-gray-400">Rata-rata laku</td>
                        <td class="px-4 py-2.5 text-end font-medium tabular-nums text-gray-950 dark:text-white">{{ $from['dailySales'] }}</td>
                        <td class="px-4 py-2.5 text-end font-medium tabular-nums text-gray-950 dark:text-white">{{ $to['dailySales'] }}</td>
                    </tr>

                    <tr>
                        <td class="px-4 py-2.5 text-gray-500 dark:text-gray-400">Buffer {{ $targetDos }} hari</td>
                        <td class="px-4 py-2.5 text-end font-medium tabular-nums text-gray-950 dark:text-white">{{ $from['bufferQty'] }}</td>
                        <td class="px-4 py-2.5 text-end font-medium tabular-nums text-gray-950 dark:text-white">{{ $to['bufferQty'] }}</td>
                    </tr>
                </tbody>

                {{-- Dampak setelah alokasi --}}
                <tbody class="divide-y divide-gray-100 border-t border-gray-200 bg-gray-50/50 dark:divide-white/5 dark:border-white/10 dark:bg-white/[0.02]">
                    <tr>
                        <td class="px-4 py-2.5 font-medium text-gray-600 dark:text-gray-300">Ketahanan stok</td>
                        <td class="px-4 py-2.5 text-end font-semibold tabular-nums text-gray-950 dark:text-white">{{ $from['dosTransition'] }}</td>
                        <td class="px-4 py-2.5 text-end font-semibold tabular-nums text-gray-950 dark:text-white">{{ $to['dosTransition'] }}</td>
                    </tr>
                    <tr>
                        <td class="px-4 py-2.5 font-medium text-gray-600 dark:text-gray-300">Proyeksi stok akhir</td>
                        <td class="px-4 py-2.5 text-end font-medium tabular-nums text-gray-700 dark:text-gray-300">{{ $from['stockAfter'] }}</td>
                        <td class="px-4 py-2.5 text-end font-medium tabular-nums text-gray-700 dark:text-gray-300">{{ $to['stockAfter'] }}</td>
                    </tr>
                    @if ($to['remainingPo'])
                        <tr>
                            <td class="px-4 py-2.5 font-medium text-gray-600 dark:text-gray-300">Sisa perlu PO</td>
                            <td class="px-4 py-2.5 text-end tabular-nums text-gray-400 dark:text-gray-500">–</td>
                            <td class="px-4 py-2.5 text-end font-semibold tabular-nums text-amber-600 dark:text-amber-400">{{ $to['remainingPo'] }}</td>
                        </tr>
                    @endif
                </tbody>
            </table>
        </div>

        {{-- Daftar distribusi terkait (collapsible) --}}
        @if (! empty($from['transfers']) || ! empty($to['transfers']))
            <div class="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                @foreach ([['side' => $from, 'arrow' => '→'], ['side' => $to, 'arrow' => '←']] as $group)
                    @php $side = $group['side']; @endphp
                    @if (! empty($side['transfers']))
                        <details class="group rounded-lg border border-gray-200 px-3.5 py-2.5 dark:border-white/10">
                            <summary class="flex cursor-pointer list-none items-center justify-between gap-2 text-xs select-none [&::-webkit-details-marker]:hidden">
                                <span class="flex items-center gap-1.5 font-medium text-gray-700 dark:text-gray-300">
                                    <svg class="size-3.5 shrink-0 text-gray-400 transition-transform duration-150 group-open:rotate-90" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                        <path fill-rule="evenodd" d="M8.22 5.22a.75.75 0 0 1 1.06 0l4.25 4.25a.75.75 0 0 1 0 1.06l-4.25 4.25a.75.75 0 0 1-1.06-1.06L11.94 10 8.22 6.28a.75.75 0 0 1 0-1.06Z" clip-rule="evenodd" />
                                    </svg>
                                    {{ $side['transfersTitle'] }}
                                </span>
                                <span class="tabular-nums text-gray-500 dark:text-gray-400">{{ $side['transfersSummary'] }}</span>
                            </summary>

                            <ul class="mt-2.5 flex max-h-40 flex-col divide-y divide-gray-100 overflow-y-auto border-t border-gray-100 pt-2 text-xs dark:divide-white/5 dark:border-white/5">
                                @foreach ($side['transfers'] as $item)
                                    <li class="flex items-start justify-between gap-3 py-1.5 first:pt-0.5 last:pb-0">
                                        <div class="min-w-0">
                                            <div class="flex items-center gap-1.5">
                                                <span class="size-1.5 shrink-0 rounded-full {{ $dotColor($item['color']) }}"></span>
                                                <span class="truncate {{ $item['isCurrent'] ? 'font-semibold text-gray-950 dark:text-white' : 'font-medium text-gray-700 dark:text-gray-300' }}">
                                                    {{ $group['arrow'] }} {{ $item['warehouse'] }}
                                                </span>
                                            </div>
                                            <div class="mt-0.5 pl-3 text-[11px] text-gray-500 dark:text-gray-400">{{ $item['meta'] }}</div>
                                        </div>
                                        <span class="shrink-0 tabular-nums {{ $item['isCurrent'] ? 'font-semibold text-gray-950 dark:text-white' : 'text-gray-600 dark:text-gray-400' }}">
                                            {{ $item['qty'] }}
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                        </details>
                    @endif
                @endforeach
            </div>
        @endif

        <p class="text-[11px] leading-relaxed text-gray-400 dark:text-gray-500">
            Proyeksi stok memperhitungkan seluruh alokasi produk ini, termasuk usulan yang belum disetujui.
        </p>
    @else
        <p class="text-xs text-gray-500 dark:text-gray-400">Rincian perhitungan tidak tersedia untuk transfer ini.</p>
    @endif
</div>
