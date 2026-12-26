@php
    [$question, $message, $button, $color] = match ($choice) {
        'approved' => ['Setujui pengiriman', isset($claim->evidence['signed_form'])
            ? 'akan diminta mengirim unit beserta formulir asli.'
            : 'akan menerima formulir PDF yang sudah terisi dan tautan unggah foto melalui WhatsApp. Unit siap dikirim setelah dealer mengunggah foto formulir yang sudah ditandatangani dan distempel.', 'Ya, setujui pengiriman', 'success'],
        'invoice_adjustment' => ['Pilih Balik Nota untuk', 'akan diberi tahu bahwa nilai retur akan mengurangi tagihan faktur terkait.', 'Ya, pilih Balik Nota', 'success'],
        'credit' => ['Pilih Nota Kredit untuk', 'akan diberi tahu bahwa nilai retur akan menjadi saldo kredit untuk pembelian berikutnya.', 'Ya, pilih Nota Kredit', 'info'],
        'exchange' => ['Pilih Tukar Barang untuk', 'akan menerima petunjuk penukaran sesuai keterangan yang Anda isi.', 'Ya, pilih Tukar Barang', 'warning'],
        'replacement' => ['Ganti unit untuk', 'akan menerima unit baru.', 'Ya, ganti unit', 'success'],
        'unchanged' => ['Kembalikan unit tanpa penggantian untuk retur', 'akan menerima unit semula. Alasan dan foto pemeriksaan akan tampil di halaman status.', 'Ya, kembalikan unit', 'danger'],
        'service' => ['Konfirmasi arahan servis untuk', 'akan diarahkan ke '.$center['name'].' dan diminta tidak mengirim unit ke depo.', 'Ya, arahkan ke servis', 'info'],
        'rejected' => ['Tolak retur', 'akan diminta untuk tidak mengirim unit.', 'Ya, tolak retur', 'danger'],
    };
@endphp
<div wire:key="confirm-return-{{ $claim->id }}" class="flex w-full flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
    <div role="alert" class="flex min-w-0 items-start gap-3 text-sm wrap-anywhere">
        <x-heroicon-o-exclamation-triangle class="size-5 shrink-0 text-amber-500" />
        <div>
            <p class="font-semibold text-gray-950 dark:text-white">{{ $question }} {{ $claim->number() }}?</p>
            <p class="mt-1 text-gray-600 dark:text-gray-300">
                Dealer {{ $claim->dealer }} {{ $message }}
                @if ($claim->status === 'awaiting_inspection')
                    Sistem akan mengirim formulir final dan hasil pemeriksaan ke WhatsApp dealer.
                @endif
                Keputusan ini tidak bisa diubah.
            </p>
        </div>
    </div>
    <div class="flex shrink-0 flex-wrap justify-end gap-3">
        <x-filament::button type="button" :color="$color" wire:click="callMountedAction({ confirmed: true })">
            {{ $button }}
        </x-filament::button>
        <x-filament::button type="button" color="gray" wire:click="cancelDecisionConfirmation">
            Kembali ke formulir
        </x-filament::button>
    </div>
</div>
