<?php

namespace App\Filament\Resources\PurchaseOrders\Pages;

use App\Filament\Resources\Corrections\Actions\CorrectionDeleteActions;
use App\Filament\Resources\Corrections\Concerns\SavesThroughCorrection;
use App\Filament\Resources\PurchaseOrders\Actions\ArsipPurchaseOrderActions;
use App\Filament\Resources\PurchaseOrders\PurchaseOrderResource;
use App\Models\Correction;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderArsipLink;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

/**
 * @property PurchaseOrder $record
 */
class EditPurchaseOrder extends EditRecord
{
    use SavesThroughCorrection;

    protected static string $resource = PurchaseOrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            CorrectionDeleteActions::single(ArsipPurchaseOrderActions::deleteWarning(...)),
        ];
    }

    /**
     * Pengiriman ulang ke SCM Arsip terjadi saat perbaikan diterapkan (PurchaseOrder::applyCorrection). SCM Arsip
     * hanya menimpa foto yang dikirim, jadi foto yang dihapus di sini tetap ada di sana.
     */
    protected function afterSave(): void
    {
        if ($this->savedCorrection?->status !== Correction::STATUS_APPLIED) {
            return;
        }

        $removed = collect($this->savedCorrection->changes)
            ->filter(fn (array $change): bool => array_key_exists($change['field'], PurchaseOrder::PHOTO_FIELDS) && blank($change['new']))
            ->map(fn (array $change): string => PurchaseOrder::PHOTO_FIELDS[$change['field']]);

        if ($removed->isNotEmpty() && $this->record->arsipLinks()->get()->contains(fn (PurchaseOrderArsipLink $link): bool => $link->wasSent())) {
            Notification::make()
                ->title($removed->implode(' dan ').' lama masih ada di SCM Arsip')
                ->body('WMS tidak bisa menghapusnya di sana. Minta tim SCM menghapusnya bila perlu.')
                ->warning()
                ->persistent()
                ->send();
        }
    }
}
