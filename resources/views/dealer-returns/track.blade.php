@use('App\Models\DealerReturn')
@use('App\Support\WhatsAppNumber')
@extends('dealer-returns.layout', ['pageTitle' => 'Cek status retur', 'copyUrl' => null])

@section('content')
    <div @class(['mx-auto max-w-md sm:mt-10' => ! $verifiedPhone && $claims->isEmpty()])>
        <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight sm:text-3xl">Cek status retur</h1>
                @if ($verifiedPhone)
                    <p class="mt-2 text-sm text-slate-600">{{ $claims->count() }} pengajuan · WhatsApp +{{ $verifiedPhone }}</p>
                @elseif ($claims->isNotEmpty())
                    <p class="mt-2 text-sm text-slate-600">Pengajuan yang Anda kirim dari perangkat ini.</p>
                @endif
            </div>
            @if ($verifiedPhone || $claims->isNotEmpty())
                <form method="post" action="{{ route('returns.track.logout') }}">
                    @csrf
                    <button type="submit" class="cursor-pointer text-sm font-medium text-[#1f4e79] hover:underline">{{ $verifiedPhone ? 'Ganti nomor' : 'Keluar dari perangkat ini' }}</button>
                </form>
            @endif
        </div>

        @if ($errors->any())
            <div role="alert" class="mb-5 border-l-2 border-red-600 bg-red-50 p-4 text-sm text-red-800">
                @foreach ($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif

        @if ($verifiedPhone || $claims->isNotEmpty())
            <div class="divide-y divide-slate-200 border-t border-slate-200 text-sm">
                @forelse ($claims as $item)
                    @php($note = $item->status === 'approved' ? $item->shippingNote() : ($item->inspectionReason() ?? last($item->history)['note'] ?? null))
                    <article class="space-y-4 py-6 wrap-anywhere">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <p class="tabular-nums text-slate-600">{{ $item->number() }} · {{ $item->created_at->format('d/m/Y H:i') }}</p>
                            @include('dealer-returns.status-label', ['status' => $item->status])
                        </div>
                        <div>
                            <h2 class="text-lg font-semibold tracking-tight text-[#1f4e79]">{{ $item->unitName() }}</h2>
                            <p class="mt-1 text-slate-600">{{ $item->dealer }}@if ($item->imei) · IMEI •••• {{ substr($item->imei, -4) }}@endif</p>
                        </div>
                        <dl class="grid gap-x-6 gap-y-3 leading-6 sm:grid-cols-2">
                            @include('dealer-returns.submission-summary', ['claim' => $item])
                            @if ($item->service_center || $item->depo_name)
                                <div>
                                    <dt class="text-slate-500">Tujuan</dt>
                                    <dd class="font-medium">{{ $item->service_center['name'] ?? 'Depo '.$item->depo_name }}</dd>
                                </div>
                            @endif
                            @if ($item->resolution)
                                <div>
                                    <dt class="text-slate-500">Hasil retur</dt>
                                    <dd class="font-semibold">{{ DealerReturn::RESOLUTIONS[$item->resolution] }}</dd>
                                </div>
                            @endif
                        </dl>
                        @if (filled($note))
                            <p class="leading-6 text-slate-600">
                                <strong class="font-medium text-slate-900">{{ $item->status === 'rejected' || $item->resolution === 'unchanged' ? 'Alasan' : 'Catatan admin' }}</strong><br>
                                {{ $note }}
                            </p>
                        @endif
                        <div class="flex flex-wrap items-center gap-x-6 gap-y-3 font-semibold text-[#1f4e79]">
                            @if (isset($item->evidence['final_form']))
                                <a href="{{ route('returns.final-form', $item->token) }}" class="inline-flex items-center gap-2 py-1 hover:underline">
                                    <x-heroicon-o-arrow-down-tray class="size-4" /> Unduh formulir final
                                </a>
                            @endif
                            @if ($item->canDealerPrint())
                                <a href="{{ route('returns.pdf', $item->token) }}" class="inline-flex items-center gap-2 py-1 hover:underline">
                                    <x-heroicon-o-arrow-down-tray class="size-4" /> Unduh PDF
                                </a>
                            @endif
                            <a href="{{ route('returns.status', $item->token) }}" class="inline-flex items-center gap-2 py-1 hover:underline">
                                {{ match ($item->status) {
                                    DealerReturn::AWAITING_SIGNATURES => 'Unggah foto formulir',
                                    'revision' => 'Kirim revisi',
                                    default => 'Lihat detail',
                                } }}
                                <x-heroicon-o-arrow-right class="size-4" aria-hidden="true" />
                            </a>
                        </div>
                    </article>
                @empty
                    <div class="space-y-3 py-6">
                        <p class="text-slate-600">Tidak ditemukan pengajuan retur untuk nomor WhatsApp ini.</p>
                        <a href="{{ route('returns.create') }}" class="font-medium text-[#1f4e79] hover:underline">Ajukan retur baru</a>
                    </div>
                @endforelse
            </div>
        @endif
        @if ($pendingPhone)
            <section class="return-section return-login text-sm">
                <div>
                    <h2>Verifikasi WhatsApp</h2>
                    <p role="status">{{ session('status') ?? 'Masukkan kode yang dikirim ke WhatsApp '.WhatsAppNumber::mask($pendingPhone).'.' }}</p>
                </div>
                <form method="post" action="{{ route('returns.track.verify') }}" class="space-y-4">
                    @csrf
                    <label class="block font-medium">Kode OTP WhatsApp
                        <input required name="otp" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" placeholder="6 digit kode OTP" autofocus>
                    </label>
                    <button type="submit" class="w-full cursor-pointer rounded-md bg-amber-500 px-6 py-3 font-semibold text-slate-950 transition hover:bg-amber-400">
                        Lihat status retur
                    </button>
                </form>
                <div class="flex flex-wrap justify-between gap-3">
                    <form method="post" action="{{ route('returns.track.otp') }}">
                        @csrf
                        <button type="submit" class="cursor-pointer font-medium text-[#1f4e79] hover:underline">Kirim ulang kode OTP</button>
                    </form>
                    <form method="post" action="{{ route('returns.track.logout') }}">
                        @csrf
                        <button type="submit" class="cursor-pointer text-slate-600 hover:underline">Ganti nomor WhatsApp</button>
                    </form>
                </div>
            </section>
        @elseif (! $verifiedPhone)
            <section class="return-section return-login text-sm">
                <div>
                    <h2>{{ $claims->isEmpty() ? 'Masuk dengan WhatsApp' : 'Lihat semua retur dengan WhatsApp' }}</h2>
                    <p>Gunakan nomor yang Anda tulis di formulir retur. Kami akan mengirim kode OTP 6 digit ke nomor tersebut.</p>
                </div>
                <form method="post" action="{{ route('returns.track.otp') }}" class="space-y-4">
                    @csrf
                    <label class="block font-medium">Nomor WhatsApp
                        <input required name="phone" type="tel" autocomplete="tel" value="{{ old('phone') }}" placeholder="081234567890" @if ($claims->isEmpty()) autofocus @endif>
                    </label>
                    <button type="submit" class="w-full cursor-pointer rounded-md bg-amber-500 px-6 py-3 font-semibold text-slate-950 transition hover:bg-amber-400">
                        Kirim kode OTP
                    </button>
                </form>
            </section>
        @endif
    </div>
@endsection
