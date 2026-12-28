@php
    [$question, $message, $button, $color] = match ($choice) {
        'approved' => ['Setujui pengiriman', 'akan menerima tautan konfirmasi melalui WhatsApp. Unit siap dikirim setelah dealer memilih Setuju.', 'Ya, setujui pengiriman', 'success'],
        'invoice_adjustment' => ['Pilih Balik Nota untuk', 'akan diberi tahu bahwa nilai retur akan mengurangi tagihan faktur terkait.', 'Ya, pilih Balik Nota', 'success'],
        'credit' => ['Pilih Nota Kredit untuk', 'akan diberi tahu bahwa nilai retur akan menjadi saldo kredit untuk pembelian berikutnya.', 'Ya, pilih Nota Kredit', 'info'],
        'exchange' => ['Pilih Tukar Barang untuk', 'akan menerima petunjuk penukaran sesuai keterangan yang Anda isi.', 'Ya, pilih Tukar Barang', 'warning'],
        'replacement' => ['Ganti unit untuk', 'akan menerima unit baru.', 'Ya, ganti unit', 'success'],
        'unchanged' => ['Kembalikan unit tanpa penggantian untuk retur', 'akan menerima unit semula. Alasan pengembalian akan tampil di halaman status.', 'Ya, kembalikan unit', 'danger'],
        'service' => ['Konfirmasi arahan servis untuk', 'akan diarahkan ke '.$center['name'].' dan diminta tidak mengirim unit ke depo.', 'Ya, arahkan ke servis', 'info'],
        'rejected' => ['Tolak retur', 'akan diminta untuk tidak mengirim unit.', 'Ya, tolak retur', 'danger'],
    };
@endphp
<dialog
    wire:key="confirm-return-{{ $claim->id }}-{{ $choice }}"
    wire:ignore.self
    x-init="$nextTick(() => $el.showModal())"
    x-on:keydown.escape.stop.prevent="$wire.cancelDecisionConfirmation()"
    x-on:cancel.prevent="$wire.cancelDecisionConfirmation()"
    role="alertdialog"
    aria-labelledby="decision-title-{{ $claim->id }}"
    aria-describedby="decision-message-{{ $claim->id }}"
    class="fixed inset-0 m-auto max-h-[90dvh] w-[92vw] max-w-lg overflow-y-auto overscroll-contain rounded-xl bg-white p-0 text-left shadow-2xl backdrop:bg-gray-950/50 dark:bg-gray-900"
>
    <div class="flex items-start gap-3 p-5 sm:p-6">
        <div class="grid size-10 shrink-0 place-items-center rounded-full bg-amber-50 dark:bg-amber-400/10">
            <x-heroicon-o-exclamation-triangle class="size-5 text-amber-600 dark:text-amber-400" aria-hidden="true" />
        </div>
        <div class="min-w-0 wrap-anywhere">
            <h2 id="decision-title-{{ $claim->id }}" class="text-base leading-6 font-semibold text-gray-950 dark:text-white">
                {{ $question }} {{ $claim->number() }}?
            </h2>
            <div id="decision-message-{{ $claim->id }}" class="mt-2 space-y-2 text-sm leading-6 text-gray-600 dark:text-gray-300">
                <p>
                    Dealer {{ $claim->dealer }} {{ $message }}
                    @if ($claim->status === 'awaiting_inspection')
                        Sistem akan mengirim hasil pemeriksaan ke WhatsApp dealer.
                    @endif
                </p>
                <p class="font-medium text-gray-950 dark:text-white">Keputusan ini tidak bisa diubah.</p>
            </div>
        </div>
    </div>
    <div class="flex flex-col-reverse gap-3 border-t border-gray-200 p-5 sm:flex-row sm:flex-wrap sm:justify-end sm:px-6 sm:py-4 dark:border-white/10">
        <x-filament::button type="button" color="gray" autofocus wire:click="cancelDecisionConfirmation" wire:loading.attr="disabled">
            Kembali ke formulir
        </x-filament::button>
        <x-filament::button type="button" :color="$color" wire:click="callMountedAction({ confirmed: true })" wire:loading.attr="disabled">
            {{ $button }}
        </x-filament::button>
    </div>
</dialog>
