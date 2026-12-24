<?php

namespace App\Filament\Resources\ApprovalRoutes\Pages;

use App\Filament\Resources\ApprovalRoutes\ApprovalRouteResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Enums\Width;

class ManageApprovalRoutes extends ManageRecords
{
    protected static string $resource = ApprovalRouteResource::class;

    protected ?string $subheading = 'Siapa yang menyetujui perbaikan SJ dan PO. Yang dipakai jalur paling khusus: depo dan jenis data, lalu depo, lalu jenis data, lalu jalur bawaan. Mengubah jalur hanya berlaku untuk perbaikan yang dikirim sesudahnya.';

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Tambah jalur')
                ->modalWidth(Width::TwoExtraLarge),
        ];
    }
}
