@use('App\Models\DealerReturn')
@php($decision = $claim->reviewStatus())

<div class="return-overview divide-y divide-gray-200 text-sm wrap-anywhere text-gray-950 dark:divide-white/10 dark:text-white">
    <div class="flex flex-wrap items-center justify-between gap-3 pb-4">
        <p @class([
            'flex items-center gap-2 font-semibold',
            'text-emerald-700 dark:text-emerald-400' => $decision === 'approved',
            'text-red-700 dark:text-red-400' => $decision === 'rejected',
            'text-amber-800 dark:text-amber-400' => $decision === 'pending',
        ])>
            <span aria-hidden="true" class="size-2 rounded-full bg-current"></span>
            {{ DealerReturn::REVIEW_LABELS[$decision] }}
        </p>
        <a href="{{ route('returns.status', $claim->token) }}" target="_blank" rel="noopener"
           class="font-medium text-blue-700 hover:underline dark:text-blue-400">Lihat status dealer</a>
    </div>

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
                @if ($claim->handed_over_on)
                    <div>
                        <dt>Serah terima</dt>
                        <dd>{{ $claim->handover_recipient }} · {{ $claim->handed_over_on->format('d/m/Y') }}</dd>
                    </div>
                    <div>
                        <dt>Referensi serah terima</dt>
                        <dd>{{ $claim->handover_reference }}</dd>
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
            @foreach ($claim->additional_data ?? [] as $key => $value)
                <div>
                    <dt>{{ $claim->form_fields[$key]['label'] }}</dt>
                    <dd>{{ $value ?? '—' }}</dd>
                </div>
            @endforeach
        </dl>
    </section>

    <section>
        <h3>{{ $claim->complaint ? 'Keluhan' : 'Kategori' }}</h3>
        <div>
            <p class="font-medium">{{ $claim->categoryLabel() }}</p>
            <p class="mt-1 leading-relaxed whitespace-pre-line text-gray-700 dark:text-gray-300">{{ $claim->complaint }}</p>
        </div>
    </section>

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
                        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ $event['status'] === 'rejected' ? 'Alasan penolakan' : 'Catatan' }}</p>
                        <p class="mt-1 whitespace-pre-line">{{ $event['note'] }}</p>
                    @endif
                </li>
            @empty
                <li>Belum ada riwayat retur.</li>
            @endforelse
        </ol>
    </section>
</div>
