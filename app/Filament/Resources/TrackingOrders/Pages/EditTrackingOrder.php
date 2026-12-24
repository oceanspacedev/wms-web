<?php

namespace App\Filament\Resources\TrackingOrders\Pages;

use App\Filament\Resources\Corrections\Actions\CorrectionDeleteActions;
use App\Filament\Resources\Corrections\Concerns\SavesThroughCorrection;
use App\Filament\Resources\TrackingOrders\Actions\VerifyNotaAction;
use App\Filament\Resources\TrackingOrders\TrackingOrderResource;
use App\Models\PurchaseOrder;
use App\Models\TrackingOrder;
use App\Models\TrackingOrderRevision;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditTrackingOrder extends EditRecord
{
    use SavesThroughCorrection;

    protected static string $resource = TrackingOrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            VerifyNotaAction::make(),
            ViewAction::make(),
            CorrectionDeleteActions::single(),
        ];
    }

    /**
     * Surat jalan yang ditandai AI "Perlu dicek" dianggap sudah dicek begitu admin menyimpan form ini,
     * juga bila tidak ada yang diubah.
     */
    protected function beforeCorrection(TrackingOrder|PurchaseOrder $record): void
    {
        if ($record->nota_verification_status === TrackingOrderRevision::STATUS_NEEDS_REVIEW) {
            $record->forceFill(['nota_verification_status' => TrackingOrderRevision::STATUS_REVIEWED])->save();
        }
    }
}
