@php
    [$question, $message, $button] = match ($choice) {
        'approved' => ['Setujui retur', 'akan diminta mengirim unit.', 'Ya, setujui retur'],
        'rejected' => ['Tolak retur', 'akan diminta untuk tidak mengirim unit.', 'Ya, tolak retur'],
    };
@endphp
<div wire:key="confirm-return-{{ $claim->id }}" class="flex w-full flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
    <div role="alert" class="flex min-w-0 items-start gap-3 text-sm wrap-anywhere">
        <x-heroicon-o-exclamation-triangle class="size-5 shrink-0 text-amber-500" />
        <div>
            <p class="font-semibold text-gray-950 dark:text-white">{{ $question }} {{ $claim->number() }}?</p>
            <p class="mt-1 text-gray-600 dark:text-gray-300">
                Dealer {{ $claim->dealer }} {{ $message }} Keputusan ini tidak bisa diubah.
            </p>
        </div>
    </div>
    <div class="flex shrink-0 flex-wrap justify-end gap-3">
        <x-filament::button type="button" :color="$choice === 'approved' ? 'success' : 'danger'" wire:click="callMountedAction({ confirmed: true })">
            {{ $button }}
        </x-filament::button>
        <x-filament::button type="button" color="gray" wire:click="cancelDecisionConfirmation">
            Kembali ke formulir
        </x-filament::button>
    </div>
</div>
