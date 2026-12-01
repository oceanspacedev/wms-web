<?php

namespace App\Filament\Resources\TrackingOrders\Pages;

use App\Filament\Resources\TrackingOrders\Actions\VerifyNotaAction;
use App\Filament\Resources\TrackingOrders\TrackingOrderResource;
use App\Models\TrackingOrderRevision;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditTrackingOrder extends EditRecord
{
    protected static string $resource = TrackingOrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            VerifyNotaAction::make(),
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }

    /**
     * Surat jalan yang ditandai AI "Perlu dicek" dianggap sudah dicek begitu admin menyimpan form ini.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if ($this->record->nota_verification_status === TrackingOrderRevision::STATUS_NEEDS_REVIEW) {
            $data['nota_verification_status'] = TrackingOrderRevision::STATUS_REVIEWED;
        }

        return $data;
    }
}
