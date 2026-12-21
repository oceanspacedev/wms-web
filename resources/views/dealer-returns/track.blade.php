@use('App\Models\DealerReturn')
@use('App\Support\WhatsAppNumber')
@extends('dealer-returns.layout', ['pageTitle' => 'Cek status retur', 'copyUrl' => null])

@section('content')
    <div class="mb-6 flex flex-col gap-4 sm:mb-10 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight sm:text-3xl lg:text-4xl">Cek status retur</h1>
            <p class="mt-2.5 text-sm leading-6 text-pretty text-slate-600 sm:mt-3 sm:text-base">
                @if ($verifiedPhone)
                    Menampilkan semua pengajuan retur untuk nomor WhatsApp <strong class="font-medium text-slate-900 tabular-nums">+{{ $verifiedPhone }}</strong>.
                @else
                    Masuk menggunakan nomor WhatsApp yang Anda isi saat mengajukan retur.
                @endif
            </p>
        </div>
        @if ($verifiedPhone)
            <form method="post" action="{{ route('returns.track.logout') }}" class="w-full sm:w-auto">
                @csrf
                <button type="submit" class="w-full cursor-pointer rounded-md border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 transition hover:bg-slate-50 sm:w-auto">
                    Ganti nomor
                </button>
            </form>
        @endif
    </div>

    @if ($errors->any())
        <div role="alert" class="mb-6 border-l-2 border-red-600 bg-red-50 p-4 text-sm text-red-800">
            @foreach ($errors->all() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    @if (session('status'))
        <div role="status" class="mb-6 border-l-2 border-emerald-600 bg-emerald-50 p-4 text-sm text-emerald-900">
            {{ session('status') }}
        </div>
    @endif

    @if ($verifiedPhone)
        @if ($claims && $claims->isNotEmpty())
            <div class="divide-y divide-slate-200 border-t border-slate-200">
                @foreach ($claims as $item)
                    @php($note = $item->inspectionReason() ?? last($item->history)['note'] ?? null)
                    <article class="flex flex-col gap-4 py-6 sm:flex-row sm:items-center sm:justify-between sm:gap-6">
                        <div class="min-w-0 space-y-2 text-sm">
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                                <span class="font-semibold text-slate-900 tabular-nums">{{ $item->number() }}</span>
                                <span @class([
                                    'inline-flex items-center gap-1.5 text-xs font-semibold',
                                    'text-emerald-700' => in_array($item->status, ['approved', 'completed'], true),
                                    'text-red-700' => $item->status === 'rejected',
                                    'text-blue-700' => ! in_array($item->status, ['approved', 'completed', 'rejected', 'pending'], true),
                                    'text-amber-800' => $item->status === 'pending',
                                ])>
                                    <span aria-hidden="true" class="size-2 rounded-full bg-current"></span>
                                    {{ DealerReturn::STATUSES[$item->status] }}
                                </span>
                                <span class="text-xs text-slate-500 tabular-nums">{{ $item->created_at->format('d M Y, H:i') }}</span>
                            </div>
                            <p class="font-medium text-slate-800 wrap-anywhere">
                                {{ $item->unitName() }}
                                <span class="text-slate-500 font-normal">@if ($item->imei) · IMEI •••• {{ substr($item->imei, -4) }} @endif · {{ $item->categoryLabel() }}</span>
                            </p>
                            <p class="text-xs text-slate-600 wrap-anywhere">
                                {{ $item->dealer }}@if ($item->service_center) · {{ $item->service_center['name'] }}@elseif ($item->depo_name) · Depo {{ $item->depo_name }}@endif
                            </p>
                            @if ($item->resolution)
                                <p class="text-sm font-medium">{{ DealerReturn::RESOLUTIONS[$item->resolution] }}</p>
                            @endif
                            @if (filled($note))
                                <p class="text-xs leading-5 text-slate-600 wrap-anywhere">
                                    <strong class="font-medium text-slate-700">{{ $item->status === 'rejected' || $item->resolution === 'unchanged' ? 'Alasan:' : 'Catatan:' }}</strong>
                                    {{ $note }}
                                </p>
                            @endif
                        </div>
                        <div class="shrink-0">
                            <a href="{{ route('returns.status', $item->token) }}"
                               class="inline-flex w-full items-center justify-center rounded-md bg-amber-500 px-4 py-2.5 text-xs font-semibold text-slate-950 shadow-xs transition hover:bg-amber-400 sm:w-auto sm:text-sm">
                                {{ $item->status === 'revision' ? 'Kirim revisi' : 'Lihat detail' }}
                            </a>
                        </div>
                    </article>
                @endforeach
            </div>
        @else
            <section class="return-section text-sm">
                <h2>Belum ada data</h2>
                <div class="space-y-4">
                    <p class="text-slate-600">Tidak ditemukan pengajuan retur untuk nomor WhatsApp ini.</p>
                    <a href="{{ route('returns.create') }}" class="inline-flex w-full justify-center rounded-md bg-amber-500 px-5 py-2.5 font-semibold text-slate-950 shadow-xs transition hover:bg-amber-400 sm:w-auto">
                        Ajukan retur baru
                    </a>
                </div>
            </section>
        @endif
    @elseif ($pendingPhone)
        <section class="return-section text-sm">
            <div>
                <h2>Verifikasi WhatsApp</h2>
                <p>Masukkan 6 digit kode OTP yang dikirim ke WhatsApp <strong class="font-medium text-slate-900 tabular-nums">{{ WhatsAppNumber::mask($pendingPhone) }}</strong>.</p>
            </div>
            <div class="space-y-5">
                <form method="post" action="{{ route('returns.track.verify') }}" class="space-y-4">
                    @csrf
                    <label class="block">Kode OTP WhatsApp
                        <input required name="otp" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" placeholder="6 digit kode OTP" autofocus>
                    </label>
                    <button type="submit" class="w-full cursor-pointer rounded-md bg-amber-500 px-6 py-3 font-semibold text-slate-950 shadow-xs transition hover:bg-amber-400 sm:w-auto">
                        Masuk & lihat status
                    </button>
                </form>
                <div class="flex flex-wrap items-center gap-4 border-t border-slate-200 pt-4 text-xs sm:text-sm">
                    <form method="post" action="{{ route('returns.track.otp') }}">
                        @csrf
                        <button type="submit" class="cursor-pointer font-medium text-amber-700 hover:underline">
                            Kirim ulang kode OTP
                        </button>
                    </form>
                    <form method="post" action="{{ route('returns.track.logout') }}">
                        @csrf
                        <button type="submit" class="cursor-pointer text-slate-600 hover:text-slate-900 hover:underline">
                            Ganti nomor WhatsApp
                        </button>
                    </form>
                </div>
            </div>
        </section>
    @else
        <section class="return-section text-sm">
            <div>
                <h2>Masuk dengan WhatsApp</h2>
                <p>Kami akan mengirim kode OTP 6 digit ke nomor WhatsApp yang pernah Anda daftarkan pada formulir retur.</p>
            </div>
            <form method="post" action="{{ route('returns.track.otp') }}" class="space-y-4">
                @csrf
                <label class="block">Nomor WhatsApp
                    <input required name="phone" type="tel" autocomplete="tel" value="{{ old('phone') }}" placeholder="081234567890" autofocus>
                </label>
                <button type="submit" class="w-full cursor-pointer rounded-md bg-amber-500 px-6 py-3 font-semibold text-slate-950 shadow-xs transition hover:bg-amber-400 sm:w-auto">
                    Kirim kode OTP
                </button>
            </form>
        </section>
    @endif
@endsection
