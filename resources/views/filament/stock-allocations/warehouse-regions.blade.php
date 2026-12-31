@if (isset($preview['pending']))
    <div wire:poll.3s="checkWarehousePreview" role="status" class="flex items-center gap-3 rounded-lg bg-gray-50 p-4 text-sm dark:bg-white/5">
        <x-filament::loading-indicator class="size-5 shrink-0" />
        <div class="grid gap-1">
            <span class="font-semibold">{{ ($preview['processing'] ?? false) ? 'Sedang membaca stok dan penjualan…' : 'File diterima. Menunggu giliran diproses…' }}</span>
            <span class="text-gray-600 dark:text-gray-400">
                @if ($preview['delayed'] ?? false)
                    File masih menunggu. Biarkan form terbuka dan minta admin periksa antrean. Tidak perlu upload ulang.
                @else
                    Biarkan form ini terbuka. Daftar gudang akan muncul otomatis.
                @endif
            </span>
        </div>
    </div>
@elseif (isset($preview['error']))
    <p role="alert" class="text-sm text-red-600 dark:text-red-400">{{ $preview['error'] }}</p>
@elseif (isset($preview['message']))
    <p role="status" class="text-sm text-gray-600 dark:text-gray-300">{{ $preview['message'] }}</p>
@elseif (empty($preview['rows']))
    <p role="status" class="text-sm font-medium text-gray-700 dark:text-gray-200">Tidak ada gudang unit yang perlu dipetakan.</p>
@else
    <section
        x-data="{ search: '', company: '' }"
        class="grid gap-3 text-sm text-gray-950 dark:text-white"
        aria-label="Pemetaan gudang"
    >
        <div class="grid gap-1">
            <h3 class="font-semibold">{{ count($preview['rows']) }} gudang perlu diperiksa</h3>
            <p class="text-gray-600 dark:text-gray-400">
                Pilih region untuk menyimpannya di Master Gudang. Pilih Lewati agar gudang tidak ikut dihitung kali ini.
                Satu kode berlaku untuk semua badan usaha yang tercantum.
            </p>
        </div>
        <div class="grid gap-2 sm:grid-cols-2">
            <x-filament::input.wrapper>
                <x-filament::input type="search" placeholder="Cari kode atau nama gudang" aria-label="Cari gudang" x-model="search" x-on:keydown.enter.prevent />
            </x-filament::input.wrapper>
            <x-filament::input.wrapper>
                <x-filament::input.select x-model="company" aria-label="Filter badan usaha di daftar gudang">
                    <option value="">Semua badan usaha</option>
                    @foreach ($preview['companies'] as $company)
                        <option value="{{ $company }}">{{ $company }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </div>
        <div class="max-h-80 divide-y divide-gray-200 overflow-y-auto rounded-lg border border-gray-200 dark:divide-white/10 dark:border-white/10">
            @foreach ($preview['rows'] as $key => $row)
                <div
                    wire:key="warehouse-region-{{ $key }}"
                    data-companies="{{ json_encode($row['companies']) }}"
                    data-search="{{ $row['code'].' '.$row['name'] }}"
                    x-show="(!company || JSON.parse($el.dataset.companies).includes(company)) && $el.dataset.search.toLowerCase().includes(search.trim().toLowerCase())"
                    class="grid items-center gap-2 p-3 sm:grid-cols-[1fr_15rem]"
                >
                    <div class="grid min-w-0 gap-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-semibold">{{ $row['code'] }}</span>
                            <x-filament::badge color="gray">{{ implode(' · ', $row['companies']) }}</x-filament::badge>
                        </div>
                        @if ($row['name'])
                            <span class="text-xs text-gray-600 dark:text-gray-300">{{ $row['name'] }}</span>
                        @endif
                        @if ($row['new'])
                            <span class="text-xs text-gray-500 dark:text-gray-400">Gudang baru · Cabang {{ $row['branch'] }}</span>
                        @endif
                    </div>
                    @if ($row['reason'])
                        <span class="text-xs text-gray-600 dark:text-gray-400">{{ $row['reason'] }}</span>
                    @else
                        <x-filament::input.wrapper>
                            <x-filament::input.select
                                wire:model="{{ $getStatePath() }}.{{ $key }}"
                                aria-label="Region {{ $row['code'] }}"
                            >
                                <option value="">Lewati</option>
                                @foreach ($preview['regions'] as $region)
                                    <option value="{{ $region }}">{{ $region }}{{ in_array($region, ['RETUR', 'OTHER'], true) ? ' · Tidak ikut alokasi' : '' }}</option>
                                @endforeach
                            </x-filament::input.select>
                        </x-filament::input.wrapper>
                    @endif
                </div>
            @endforeach
        </div>
    </section>
@endif
