@use('App\Models\DealerReturn')
@use('App\Support\DealerReturnForm')
@php($decision = $claim->reviewStatus())

<div class="return-overview divide-y divide-gray-200 text-sm wrap-anywhere text-gray-950 dark:divide-white/10 dark:text-white">
    <div class="flex flex-wrap items-center justify-between gap-3 pb-4">
        <p @class([
            'flex items-center gap-2 font-semibold',
            'text-emerald-700 dark:text-emerald-400' => $decision === 'completed',
            'text-red-700 dark:text-red-400' => $decision === 'rejected',
            'text-blue-700 dark:text-blue-400' => in_array($decision, ['service', 'approved'], true),
            'text-amber-800 dark:text-amber-400' => in_array($decision, ['pending', 'awaiting_inspection'], true),
        ])>
            <span aria-hidden="true" class="size-2 rounded-full bg-current"></span>
            {{ $claim->adminStatusLabel() }}
        </p>
        <div class="flex flex-wrap gap-4 font-medium text-blue-700 dark:text-blue-400">
            @if (isset($claim->evidence['final_form']))
                <a href="{{ route('returns.final-form', $claim->token) }}" class="hover:underline">Unduh formulir final</a>
            @endif
            <a href="{{ route('returns.pdf', $claim->token) }}" class="hover:underline">Unduh PDF</a>
            <a href="{{ route('returns.print', $claim->token) }}" target="_blank" rel="noopener" class="hover:underline">Cetak formulir</a>
            <a href="{{ route('returns.word', $claim->token) }}" class="hover:underline">Unduh Word</a>
            <a href="{{ route('returns.status', $claim->token) }}" target="_blank" rel="noopener" class="hover:underline">Lihat status dealer</a>
        </div>
    </div>

    @if ($claim->service_center)
        <section>
            <h3>Service Center tujuan</h3>
            <div>
                <p class="font-medium">{{ $claim->service_center['name'] }}</p>
                <p class="mt-1 whitespace-pre-line">{{ $claim->service_center['address'] }}</p>
                <p class="mt-1">WhatsApp +{{ $claim->service_center['whatsapp'] }}</p>
            </div>
        </section>
    @endif

    @if ($decision === 'awaiting_inspection' || $claim->inspectionDetails())
        <section>
            <h3>Pemeriksaan gudang</h3>
            <dl>
                <div>
                    <dt>Barang diterima</dt>
                    <dd>{{ collect($claim->history)->firstWhere('status', 'awaiting_inspection')['at'] ?? 'Belum tercatat' }}</dd>
                </div>
                <div>
                    <dt>Pemeriksa</dt>
                    <dd>{{ $decision === 'awaiting_inspection' ? auth()->user()->name : (last($claim->history)['by'] ?? '—') }}</dd>
                </div>
                @if ($inspection = $claim->inspectionDetails())
                    <div>
                        <dt>IMEI unit dan faktur</dt>
                        <dd>{{ $inspection['imei_match'] === 'yes' ? 'Sesuai' : 'Tidak sesuai' }}</dd>
                    </div>
                    <div>
                        <dt>Hasil pengecekan</dt>
                        <dd>{{ $inspection['findings'] }}</dd>
                    </div>
                @endif
            </dl>
        </section>
    @endif

    @if ($claim->inbound_tracking_number || $claim->resolution)
        <section>
            <h3>Penanganan retur</h3>
            <dl>
                @if ($claim->inbound_tracking_number)
                    <div>
                        <dt>Resi ke depo</dt>
                        <dd>{{ $claim->inbound_carrier }} · {{ $claim->inbound_tracking_number }}</dd>
                    </div>
                @endif
                @if ($claim->resolution)
                    <div>
                        <dt>Hasil retur</dt>
                        <dd>{{ DealerReturn::RESOLUTIONS[$claim->resolution] }}</dd>
                    </div>
                @endif
                @if ($claim->outbound_tracking_number)
                    <div>
                        <dt>Resi ke dealer</dt>
                        <dd>{{ $claim->outbound_carrier }} · {{ $claim->outbound_tracking_number }}</dd>
                    </div>
                @endif
            </dl>
        </section>
    @endif

    <section>
        <h3>Data dealer</h3>
        <dl>
            <div>
                <dt>Nama dealer</dt>
                <dd>{{ $claim->dealer }}@if ($claim->dealer_code) · {{ $claim->dealer_code }}@endif</dd>
            </div>
            <div>
                <dt>{{ $claim->depo_name ? 'Depo' : 'Sumber pengajuan' }}</dt>
                <dd>{{ $claim->depo_name ?? 'Form umum' }}</dd>
            </div>
            <div>
                <dt>Penanggung jawab</dt>
                <dd>{{ $claim->pic }}</dd>
            </div>
            <div>
                <dt>No. telepon</dt>
                <dd>{{ $claim->phone }}</dd>
            </div>
            @foreach (DealerReturnForm::DEALER as $key => $label)
                @isset($claim->additional_data[$key])
                    <div>
                        <dt>{{ $claim->form_fields[$key]['label'] ?? $label }}{{ $key === 'reported_dealer_code' ? ' (isian dealer)' : '' }}</dt>
                        <dd>{{ $claim->additional_data[$key] }}</dd>
                    </div>
                @endisset
            @endforeach
            @foreach ($claim->additional_data ?? [] as $key => $value)
                @if (str_starts_with($key, 'extra_') && ($claim->form_fields[$key]['group'] ?? null) === 'dealer')
                    <div>
                        <dt>{{ $claim->form_fields[$key]['label'] ?? $key }}</dt>
                        <dd>{{ is_array($value) ? implode(', ', $value) : ($value ?? '—') }}</dd>
                    </div>
                @endif
            @endforeach
        </dl>
    </section>

    <section>
        <h3>Unit dan pembelian</h3>
        <dl>
            <div>
                <dt>Produk</dt>
                <dd>{{ $claim->unitName() }}</dd>
            </div>
            <div>
                <dt>IMEI</dt>
                <dd class="tabular-nums">{{ $claim->imei ?? '—' }}</dd>
            </div>
            <div>
                <dt>No. faktur</dt>
                <dd>{{ $claim->invoice ?? '—' }}</dd>
            </div>
            <div>
                <dt>Tanggal pembelian</dt>
                <dd>
                    @if ($claim->purchased_at)
                        {{ $claim->purchased_at->format('d/m/Y') }} · {{ $claim->purchased_at->diffInDays($claim->created_at->startOfDay()) }} hari saat diajukan
                    @else
                        —
                    @endif
                </dd>
            </div>
            @if ($claim->sold_at)
                <div>
                    <dt>Tanggal penjualan ke konsumen</dt>
                    <dd>{{ $claim->sold_at->format('d/m/Y') }}</dd>
                </div>
            @endif
            @foreach (array_diff_key($claim->additional_data ?? [], DealerReturnForm::DEALER, DealerReturnForm::CONDITION) as $key => $value)
                @continue(str_starts_with($key, 'extra_') && in_array($claim->form_fields[$key]['group'] ?? null, ['dealer', 'condition'], true))
                <div>
                    <dt>{{ $claim->form_fields[$key]['label'] ?? DealerReturnForm::UNIT[$key] ?? $key }}</dt>
                    <dd>{{ is_array($value) ? implode(', ', $value) : ($value ?? '—') }}</dd>
                </div>
            @endforeach
        </dl>
    </section>

    <section>
        <h3>{{ $claim->complaint ? 'Keluhan' : 'Kategori' }}</h3>
        <div>
            @if ($claim->category)
                <p class="font-medium">{{ $claim->categoryLabel() }}</p>
            @endif
            <p class="mt-1 leading-relaxed whitespace-pre-line text-gray-700 dark:text-gray-300">{{ $claim->complaint }}</p>
        </div>
    </section>

    @if (isset($claim->additional_data['declaration']))
        <section>
            <h3>Kondisi dan permintaan dealer</h3>
            <dl>
                @foreach (DealerReturnForm::CONDITION as $key => $label)
                    @isset($claim->additional_data[$key])
                        <div>
                            <dt>{{ $claim->form_fields[$key]['label'] ?? $label }}</dt>
                            <dd>{{ implode(', ', (array) $claim->additional_data[$key]) }}</dd>
                        </div>
                    @endisset
                @endforeach
                @foreach ($claim->additional_data ?? [] as $key => $value)
                    @if (str_starts_with($key, 'extra_') && ($claim->form_fields[$key]['group'] ?? null) === 'condition')
                        <div>
                            <dt>{{ $claim->form_fields[$key]['label'] ?? $key }}</dt>
                            <dd>{{ is_array($value) ? implode(', ', $value) : ($value ?? '—') }}</dd>
                        </div>
                    @endif
                @endforeach
            </dl>
        </section>
    @endif

    @if ($decision === DealerReturn::AWAITING_SIGNATURES)
        <p class="py-3 font-medium">Menunggu dealer mengunggah foto formulir bertanda tangan dan stempel. Penerimaan unit tersedia setelah foto diunggah.</p>
    @elseif (isset($claim->evidence['signed_form']) && $decision === 'approved')
        <p class="py-3 font-medium">Saat unit tiba, cocokkan nomor retur, tanda tangan dealer dan sales, serta stempel pada formulir asli dengan foto.</p>
    @endif
    @include('dealer-returns.evidence-gallery')

    <section>
        <h3>Riwayat retur</h3>
        <ol class="space-y-4">
            @forelse ($claim->history as $event)
                <li>
                    <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                        <p class="font-medium">{{ DealerReturn::STATUSES[$event['status']] }} · {{ $event['by'] }}</p>
                        <span class="text-xs text-gray-500 tabular-nums dark:text-gray-400">{{ $event['at'] }}</span>
                    </div>
                    @if (filled($event['note']))
                        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ match ($event['status']) {
                            'rejected' => 'Alasan penolakan',
                            'awaiting_handover', 'completed' => $claim->resolution === 'unchanged' ? 'Alasan pengembalian' : 'Catatan',
                            default => 'Catatan',
                        } }}</p>
                        <p class="mt-1 whitespace-pre-line">{{ $event['note'] }}</p>
                    @endif
                </li>
            @empty
                <li>Belum ada riwayat retur.</li>
            @endforelse
        </ol>
    </section>
</div>
