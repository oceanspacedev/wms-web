<!doctype html>
<html lang="id" class="overflow-x-clip">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>{{ $pageTitle }} · WMS</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('images/logo.svg') }}">
    <link rel="stylesheet" href="{{ asset('fonts/filament/filament/inter/index.css') }}">
    @vite('resources/css/app.css')
</head>
<body class="dealer-return min-h-screen w-full overflow-x-clip bg-white font-sans text-slate-900 antialiased">
<header class="sticky top-0 z-30 border-b border-slate-200 bg-white/95 backdrop-blur-sm">
    <div class="mx-auto flex max-w-5xl items-center justify-between gap-2 px-4 py-3 sm:gap-4 sm:px-8 sm:py-4">
        <div class="flex min-w-0 items-center gap-2.5 sm:gap-4">
            <a href="{{ route('returns.create') }}" class="flex shrink-0 items-center" aria-label="WMS">
                <img src="{{ asset('images/logo.svg') }}" alt="WMS" class="h-6 w-auto sm:h-7">
            </a>
            <span class="hidden border-l border-slate-300 pl-3 text-xs font-medium whitespace-nowrap text-slate-600 min-[420px]:inline sm:pl-4 sm:text-sm">Portal Dealer</span>
        </div>
        <div class="flex shrink-0 items-center gap-3 sm:gap-4">
            @if (request()->routeIs('returns.track'))
                <a href="{{ route('returns.create') }}" class="py-1.5 text-xs font-medium whitespace-nowrap text-slate-600 hover:text-slate-950 sm:text-sm">Ajukan retur</a>
            @else
                <a href="{{ route('returns.track') }}" class="py-1.5 text-xs font-medium whitespace-nowrap text-slate-600 hover:text-slate-950 sm:text-sm">Cek status retur</a>
            @endif
            @if ($copyUrl)
                <button type="button" id="copy-link" data-url="{{ $copyUrl }}" class="flex cursor-pointer items-center gap-1.5 py-1.5 text-xs font-medium whitespace-nowrap text-slate-600 hover:text-slate-950 sm:gap-2 sm:text-sm">
                    <x-heroicon-o-link class="size-3.5 shrink-0 sm:size-4" aria-hidden="true" />
                    <span class="hidden min-[360px]:inline" aria-live="polite">Salin tautan</span>
                </button>
            @endif
        </div>
    </div>
</header>
<main class="mx-auto w-full max-w-5xl px-4 pt-6 pb-14 sm:px-8 sm:pt-12 sm:pb-16">
    @yield('content')
</main>
@if ($copyUrl)
    <script>
        document.querySelector('#copy-link').addEventListener('click', async function () {
            try {
                await navigator.clipboard.writeText(this.dataset.url);
                this.querySelector('span').textContent = 'Tautan disalin';
            } catch {
                window.prompt('Salin tautan', this.dataset.url);
            }
        });
    </script>
@endif
</body>
</html>
