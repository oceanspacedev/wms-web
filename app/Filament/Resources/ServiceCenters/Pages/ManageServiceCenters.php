<?php

namespace App\Filament\Resources\ServiceCenters\Pages;

use App\Filament\Resources\ServiceCenters\ServiceCenterResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageServiceCenters extends ManageRecords
{
    protected static string $resource = ServiceCenterResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Tambah Service Center')->modalHeading('Tambah Service Center')
                ->createAnother(false)->modalSubmitActionLabel('Simpan')->successNotificationTitle('Service Center ditambahkan'),
        ];
    }
}
