@php
    /** @var \App\Models\Correction $correction */
    $changes = $correction->displayChanges();
    $steps = $correction->steps;
    // Hanya langkah yang sedang giliran "Menunggu"; langkah sesudahnya "Belum", seperti di aplikasi
    $turnId = $correction->currentStep()?->id;
    $stepColors = [
        'waiting' => 'bg-warning-50 text-warning-700 ring-warning-600/20 dark:bg-warning-400/10 dark:text-warning-400',
        'approved' => 'bg-success-50 text-success-700 ring-success-600/20 dark:bg-success-400/10 dark:text-success-400',
        'rejected' => 'bg-danger-50 text-danger-700 ring-danger-600/20 dark:bg-danger-400/10 dark:text-danger-400',
        'skipped' => 'bg-gray-50 text-gray-600 ring-gray-500/20 dark:bg-white/5 dark:text-gray-400',
    ];
@endphp

<div class="space-y-4 text-sm">
    <div class="flex flex-wrap gap-x-6 gap-y-1 text-xs text-gray-500 dark:text-gray-400">
        <span class="font-semibold text-gray-950 dark:text-white">{{ $correction->record_label }}</span>
        <span>{{ $correction->isDelete() ? 'Hapus data' : 'Ubah data' }}</span>
        <span>Diajukan {{ $correction->user_name }}, {{ $correction->created_at?->translatedFormat('d M Y H:i') }}</span>
        <span>Lewat {{ \App\Models\Correction::CHANNEL_LABELS[$correction->channel] ?? $correction->channel }}</span>
    </div>

    <div class="rounded-lg bg-gray-50 px-4 py-3 text-gray-700 ring-1 ring-gray-950/5 dark:bg-white/5 dark:text-gray-300 dark:ring-white/10">
        <span class="text-xs text-gray-500 dark:text-gray-400">Alasan</span>
        <p class="mt-0.5">{{ $correction->reason }}</p>
    </div>

    @if ($changes !== [])
        <div class="overflow-x-auto rounded-xl ring-1 ring-gray-950/5 dark:ring-white/10">
            <table class="w-full divide-y divide-gray-200 dark:divide-white/5">
                <thead class="bg-gray-50 dark:bg-white/5">
                    <tr class="text-xs text-gray-500 dark:text-gray-400">
                        <th class="px-4 py-2.5 text-start font-medium">Kolom</th>
                        <th class="px-4 py-2.5 text-start font-medium">{{ $correction->isDelete() ? 'Isi yang dihapus' : 'Sebelum' }}</th>
                        @unless ($correction->isDelete())
                            <th class="px-4 py-2.5 text-start font-medium">Sesudah</th>
                        @endunless
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 text-gray-700 dark:divide-white/5 dark:text-gray-300">
                    @foreach ($changes as $change)
                        <tr>
                            <td class="px-4 py-2.5 align-top font-medium text-gray-950 dark:text-white">{{ $change['label'] }}</td>
                            @foreach ($correction->isDelete() ? ['old'] : ['old', 'new'] as $side)
                                <td class="px-4 py-2.5 align-top">
                                    @if ($change[$side] === null)
                                        <span class="text-gray-400 dark:text-gray-500">Kosong</span>
                                    @elseif ($change['kind'] === 'photo')
                                        <a href="{{ $change[$side] }}" target="_blank" rel="noopener">
                                            <img src="{{ $change[$side] }}" alt="{{ $change['label'] }}" class="h-40 w-auto max-w-full rounded-lg object-contain ring-1 ring-gray-950/10 dark:ring-white/10" loading="lazy">
                                        </a>
                                    @else
                                        <span @class(['font-semibold text-success-700 dark:text-success-400' => $side === 'new'])>{{ $change[$side] }}</span>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($steps->isNotEmpty())
        <div class="space-y-2">
            <p class="text-xs text-gray-500 dark:text-gray-400">Jalur persetujuan</p>
            <ol class="space-y-2">
                @foreach ($steps as $step)
                    @php
                        $later = $step->status === 'waiting' && $step->id !== $turnId;
                    @endphp
                    <li class="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <span class="text-xs text-gray-400 dark:text-gray-500">{{ $step->position }}.</span>
                        <span class="font-medium text-gray-950 dark:text-white">{{ $step->label }}</span>
                        <span class="rounded-md px-2 py-0.5 text-xs font-medium ring-1 {{ $later ? $stepColors['skipped'] : ($stepColors[$step->status] ?? $stepColors['skipped']) }}">
                            {{ $later ? 'Belum' : (\App\Models\CorrectionStep::STATUS_LABELS[$step->status] ?? $step->status) }}
                        </span>
                        @if ($step->decider_name)
                            <span class="text-xs text-gray-500 dark:text-gray-400">{{ $step->decider_name }}, {{ $step->decided_at?->translatedFormat('d M Y H:i') }}</span>
                        @endif
                        @if ($step->note)
                            <span class="w-full ps-5 text-xs text-gray-600 dark:text-gray-300">Catatan: {{ $step->note }}</span>
                        @endif
                    </li>
                @endforeach
            </ol>
        </div>
    @endif
</div>
