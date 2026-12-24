<?php

namespace App\Filament\Resources\PurchaseOrders\Pages;

use App\Filament\Resources\PurchaseOrders\Actions\ArsipPurchaseOrderActions;
use App\Filament\Resources\PurchaseOrders\PurchaseOrderResource;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderArsipLink;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditPurchaseOrder extends EditRecord
{
    protected static string $resource = PurchaseOrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make()
                ->modalDescription(fn (PurchaseOrder $record): ?string => ArsipPurchaseOrderActions::deleteWarning(collect([$record]))),
        ];
    }

    /**
     * Foto yang diganti dikirim ulang ke setiap PO di SCM Arsip, juga saat No. DO dibetulkan karena
     * nomor itu ada di nama fotonya. Perubahan data lain tidak.
     */
    protected function afterSave(): void
    {
        if (! $this->record->wasChanged(['no_do', ...array_keys(PurchaseOrder::PHOTO_FIELDS)])) {
            return;
        }

        $links = $this->record->arsipLinks()->get();
        $links->each->queueSending();

        // SCM Arsip hanya menimpa foto yang dikirim, jadi foto yang dihapus di sini tetap ada di sana
        $removed = collect(PurchaseOrder::PHOTO_FIELDS)
            ->filter(fn (string $label, string $field): bool => $this->record->wasChanged($field) && blank($this->record->getAttribute($field)));

        if ($removed->isNotEmpty() && $links->contains(fn (PurchaseOrderArsipLink $link): bool => $link->wasSent())) {
            Notification::make()
                ->title($removed->implode(' dan ').' lama masih ada di SCM Arsip')
                ->body('WMS tidak bisa menghapusnya di sana. Minta tim SCM menghapusnya bila perlu.')
                ->warning()
                ->persistent()
                ->send();
        }
    }
}
