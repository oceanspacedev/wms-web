@use('App\Models\DealerReturn')
@extends('dealer-returns.layout', ['pageTitle' => $claim->number(), 'copyUrl' => route('returns.status', $claim->token)])

@section('content')
    @php
        $note = $claim->status === 'approved' ? $claim->shippingNote() : (last($claim->history)['note'] ?? null);
        $details = $claim->additional_data ?? [];
    @endphp
    <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight sm:text-3xl">Status retur</h1>
            <p class="mt-2 text-sm tabular-nums text-slate-600">{{ $claim->number() }} · Diajukan {{ $claim->created_at->format('d/m/Y H:i') }}</p>
        </div>
        @include('dealer-returns.status-label', ['status' => $claim->status])
    </div>

    <section class="return-section text-sm leading-6">
        @if ($claim->status === DealerReturn::AWAITING_SIGNATURES)
            <h2>Lengkapi formulir</h2>
            <div class="space-y-4">
                <p class="font-semibold">Admin gudang menyetujui pengiriman untuk pemeriksaan. Lengkapi formulir sebelum mengirim unit.</p>
                <p>{{ $claim->approvalNotice() }}</p>
                @if (filled($note))
                    <p class="wrap-anywhere whitespace-pre-line"><strong>Catatan admin</strong><br>{{ $note }}</p>
                @endif
                @if ($canPrint)
                    <a href="{{ route('returns.pdf', $claim->token) }}" class="inline-flex items-center gap-2 rounded-md border border-[#1f4e79] px-4 py-2 font-semibold text-[#1f4e79] hover:bg-blue-50">
                        <x-heroicon-o-arrow-down-tray class="size-4" /> Unduh PDF
                    </a>
                @endif
                @if ($uploadUrl)
                    @include('dealer-returns.signed-form')
                @elseif (! $canSeeDetails)
                    <a href="{{ route('returns.track') }}" class="inline-flex font-semibold text-[#1f4e79] hover:underline">Verifikasi WhatsApp untuk mengunduh PDF dan mengunggah foto</a>
                @endif
            </div>
        @elseif ($claim->status === 'approved')
            <h2>Petunjuk pengiriman</h2>
            <div class="space-y-2">
                @if (session('signed_return_id') === $claim->id)
                    <p role="status" class="font-semibold text-emerald-700">Foto formulir berhasil diunggah. Unit siap dikirim.</p>
                @endif
                <p class="font-semibold">{{ $claim->depo_name ? 'Kirim unit ke depo '.$claim->depo_name : 'Silakan kirim unit ke alamat retur yang diberikan admin.' }}</p>
                <p class="text-slate-600">Sertakan formulir asli dan cantumkan nomor retur <strong class="font-medium text-slate-900">{{ $claim->number() }}</strong> pada paket.</p>
                <p class="font-medium">{{ $claim->approvalNotice() }}</p>
                @if (filled($note))
                    <p class="pt-2 font-medium">Catatan admin</p>
                    <p class="wrap-anywhere whitespace-pre-line">{{ $note }}</p>
                @endif
            </div>
        @elseif ($claim->status === 'service')
            <h2>Service Center tujuan</h2>
            <div class="space-y-2 wrap-anywhere">
                <p><strong>Jangan kirim unit ke depo.</strong></p>
                <p>Anda bisa menghubungi Service Center melalui WhatsApp atau langsung membawa unit ke alamat berikut.</p>
                <p class="pt-2 font-semibold">{{ $claim->service_center['name'] }}</p>
                <p class="whitespace-pre-line">{{ $claim->service_center['address'] }}</p>
                <a href="https://wa.me/{{ $claim->service_center['whatsapp'] }}" target="_blank" rel="noopener noreferrer"
                   class="inline-flex items-center gap-2 font-medium text-emerald-700 underline underline-offset-4">
                    <x-heroicon-o-chat-bubble-left-ellipsis class="size-5" aria-hidden="true" />
                    WhatsApp +{{ $claim->service_center['whatsapp'] }}
                </a>
                <p class="pt-2 font-medium">Catatan admin</p>
                <p class="whitespace-pre-line">{{ $note }}</p>
            </div>
        @elseif (isset(DealerReturn::PROGRESS[$claim->status]))
            <h2>{{ $claim->resolution ? 'Hasil retur' : 'Langkah berikutnya' }}</h2>
            <div class="space-y-2 wrap-anywhere">
                @if ($claim->resolution)
                    <p class="font-semibold">{{ DealerReturn::RESOLUTIONS[$claim->resolution] }}</p>
                @endif
                @if ($canSeeDetails && isset($claim->evidence['final_form']))
                    @if ($inspection = $claim->inspectionDetails())
                        <p>IMEI unit dan faktur {{ $inspection['imei_match'] === 'yes' ? 'sesuai' : 'tidak sesuai' }}.</p>
                        <p class="whitespace-pre-line">{{ $inspection['findings'] }}</p>
                    @endif
                    <a href="{{ route('returns.final-form', $claim->token) }}" class="font-medium text-blue-700 hover:underline">Unduh formulir final</a>
                @endif
                @if ($claim->status === 'completed' && $claim->freshSettlementMessage())
                    <p>{{ $claim->freshSettlementMessage() }}</p>
                @endif
                @if ($claim->status === 'completed')
                    @if ($claim->resolution !== 'unchanged' && filled($claim->inspectionReason()))
                        <p class="font-medium">Keterangan admin</p>
                        <p class="whitespace-pre-line">{{ $claim->inspectionReason() }}</p>
                    @endif
                @endif
                @if ($claim->resolution === 'unchanged' && filled($claim->inspectionReason()))
                    <p class="font-medium">Alasan pengembalian</p>
                    <p class="whitespace-pre-line">{{ $claim->inspectionReason() }}</p>
                    @if (isset($claim->evidence['inspection']))
                        <details class="py-1">
                            <summary class="cursor-pointer font-medium text-blue-700">Lihat foto hasil pemeriksaan</summary>
                            <img src="{{ route('returns.inspection-photo', $claim->token) }}" loading="lazy" alt="Foto hasil pemeriksaan fisik unit" class="mt-3 max-h-96 w-full rounded-md bg-slate-50 object-contain">
                        </details>
                    @endif
                @endif
                <p>{{ DealerReturn::PROGRESS[$claim->status] }}</p>
                @if (filled($note) && ! in_array($claim->status, ['awaiting_handover', 'completed'], true))
                    <p class="pt-2 font-medium">Catatan admin</p>
                    <p class="whitespace-pre-line">{{ $note }}</p>
                @endif
            </div>
        @elseif ($claim->status === 'rejected')
            <h2>Alasan penolakan</h2>
            <div class="space-y-3">
                @if (filled($note))
                    <p class="wrap-anywhere whitespace-pre-line">{{ $note }}</p>
                @endif
                <p class="text-slate-600"><strong class="font-semibold text-slate-900">Jangan kirim unit ke depo.</strong> Hubungi {{ $claim->depo_name ? 'depo '.$claim->depo_name : 'admin' }} jika perlu penjelasan.</p>
            </div>
        @elseif (session('submitted_return_id') === $claim->id)
            <div role="status" class="col-span-full flex items-start gap-3 rounded-lg border border-emerald-200 bg-emerald-50 p-4 text-emerald-950 sm:p-5">
                <x-heroicon-s-check-circle class="size-6 shrink-0 text-emerald-600" aria-hidden="true" />
                <div>
                    <h2>Terima kasih! Pengajuan retur Anda berhasil dikirim.</h2>
                    <p class="mt-1 text-emerald-900!">Mohon tunggu verifikasi dari tim kami. Jika disetujui, Anda akan menerima formulir PDF yang sudah terisi dan tautan unggah foto melalui WhatsApp.</p>
                </div>
            </div>
        @else
            <h2>Langkah berikutnya</h2>
            <p>Admin gudang akan memeriksa pengajuan. Tunggu persetujuan sebelum mencetak dan menandatangani formulir. Jangan kirim unit dulu.</p>
        @endif
    </section>

    @if ($claim->inbound_tracking_number || $claim->outbound_tracking_number)
        <section class="return-section text-sm">
            <h2>Resi pengiriman</h2>
            <dl class="grid gap-4 wrap-anywhere sm:grid-cols-2">
                @if ($claim->inbound_tracking_number)
                    <div>
                        <dt class="text-slate-500">Ke depo · {{ $claim->inbound_carrier }}</dt>
                        <dd class="mt-1 font-medium">{{ $claim->inbound_tracking_number }}</dd>
                    </div>
                @endif
                @if ($claim->outbound_tracking_number)
                    <div>
                        <dt class="text-slate-500">Ke dealer · {{ $claim->outbound_carrier }}</dt>
                        <dd class="mt-1 font-medium">{{ $claim->outbound_tracking_number }}</dd>
                    </div>
                @endif
            </dl>
        </section>
    @endif

    <section class="return-section text-sm">
        <h2>Ringkasan pengajuan</h2>
        <div class="space-y-5">
            <dl class="grid gap-x-6 gap-y-4 leading-6 sm:grid-cols-2">
                <div>
                    <dt class="text-slate-500">Produk</dt>
                    <dd class="font-medium wrap-anywhere">{{ $claim->unitName() }}</dd>
                    @if ($canSeeDetails && ($variant = implode(' · ', array_filter([$details['color'] ?? null, $details['memory'] ?? null]))))
                        <dd class="text-slate-600 wrap-anywhere">{{ $variant }}</dd>
                    @endif
                </div>
                @if ($claim->imei)
                    <div>
                        <dt class="text-slate-500">IMEI</dt>
                        <dd class="font-medium tabular-nums">•••• {{ substr($claim->imei, -4) }}</dd>
                        @if ($canSeeDetails && filled($details['imei_2'] ?? null))
                            <dd class="font-medium tabular-nums">•••• {{ substr($details['imei_2'], -4) }}</dd>
                        @endif
                    </div>
                @endif
                @if ($canSeeDetails)
                    @include('dealer-returns.submission-summary')
                @endif
            </dl>
            <div class="flex flex-wrap gap-x-5 gap-y-3 font-medium text-[#1f4e79]">
                @if ($canPrint)
                    @if ($claim->status !== DealerReturn::AWAITING_SIGNATURES)
                        <a class="inline-flex items-center gap-2 hover:underline" href="{{ route('returns.pdf', $claim->token) }}">
                            <x-heroicon-o-arrow-down-tray class="size-4" /> Unduh PDF
                        </a>
                    @endif
                    <a class="inline-flex items-center gap-2 hover:underline" href="{{ route('returns.print', $claim->token) }}" target="_blank" rel="noopener">
                        <x-heroicon-o-printer class="size-4" /> Cetak formulir
                    </a>
                    <a class="inline-flex items-center gap-2 hover:underline" href="{{ route('returns.word', $claim->token) }}">
                        <x-heroicon-o-arrow-down-tray class="size-4" /> Unduh Word
                    </a>
                @elseif (! $canSeeDetails && $claim->status !== DealerReturn::AWAITING_SIGNATURES)
                    <a href="{{ route('returns.track') }}" class="hover:underline">Verifikasi WhatsApp untuk melihat detail pengajuan</a>
                @endif
            </div>
        </div>
    </section>

    <section class="return-section text-sm">
        <h2>Riwayat pengajuan</h2>
        <ol class="border-l border-slate-200">
            @foreach (array_reverse($claim->history ?? []) as $event)
                <li class="relative pb-5 pl-5 last:pb-0">
                    <span aria-hidden="true" @class([
                        'absolute top-1 -left-1.5 size-3 rounded-full ring-4 ring-white',
                        'bg-slate-300' => ! $loop->first,
                        'bg-emerald-600' => $loop->first && in_array($event['status'], ['approved', 'completed'], true),
                        'bg-red-600' => $loop->first && $event['status'] === 'rejected',
                        'bg-blue-600' => $loop->first && ! in_array($event['status'], ['approved', 'completed', 'rejected', 'pending'], true),
                        'bg-amber-500' => $loop->first && $event['status'] === 'pending',
                    ])></span>
                    <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                        <span class="font-medium">{{ DealerReturn::STATUSES[$event['status']] }}</span>
                        <span class="text-slate-500 tabular-nums">{{ $event['at'] }}</span>
                    </div>
                    @if (! $loop->first && filled($event['note'] ?? null) && $event['status'] !== 'awaiting_handover' && ! ($event['status'] === DealerReturn::AWAITING_SIGNATURES && $claim->status === 'approved'))
                        <p class="mt-1 leading-6 wrap-anywhere whitespace-pre-line text-slate-600">{{ $event['note'] }}</p>
                    @endif
                </li>
            @endforeach
        </ol>
    </section>

    <div class="flex flex-col gap-4 border-t border-slate-200 pt-6 text-sm sm:flex-row sm:items-center sm:justify-between sm:gap-5">
        <p class="max-w-md leading-6 text-slate-600">Simpan tautan ini untuk memantau retur Anda.</p>
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
            <a href="{{ route('returns.track') }}" class="w-full rounded-md border border-slate-300 bg-white px-5 py-3 text-center font-medium text-slate-700 transition hover:bg-slate-50 sm:w-auto">Semua retur saya</a>
            <a href="{{ route('returns.create') }}" class="w-full shrink-0 rounded-md bg-amber-500 px-6 py-3 text-center font-semibold text-slate-950 shadow-xs transition hover:bg-amber-400 sm:w-auto">Ajukan retur baru</a>
        </div>
    </div>
@endsection
