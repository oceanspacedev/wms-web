<?php

namespace App\Filament\Resources\TrackingOrders\Pages;

use App\Filament\Resources\TrackingOrders\Actions\DataPengirimanAction;
use App\Filament\Resources\TrackingOrders\Actions\MatchResolutionActions;
use App\Filament\Resources\TrackingOrders\Actions\VerifyNotaAction;
use App\Filament\Resources\TrackingOrders\TrackingOrderResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewTrackingOrder extends ViewRecord
{
    protected static string $resource = TrackingOrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DataPengirimanAction::make(),
            MatchResolutionActions::make(),
            VerifyNotaAction::make(),
            EditAction::make(),
        ];
    }
}
