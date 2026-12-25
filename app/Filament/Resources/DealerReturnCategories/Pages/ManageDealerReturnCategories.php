<?php

namespace App\Filament\Resources\DealerReturnCategories\Pages;

use App\Filament\Resources\DealerReturnCategories\DealerReturnCategoryResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Enums\Width;

class ManageDealerReturnCategories extends ManageRecords
{
    protected static string $resource = DealerReturnCategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Tambah kategori')
                ->modalHeading('Tambah kategori retur')
                ->schema(DealerReturnCategoryResource::categoryFields())
                ->modalWidth(Width::FourExtraLarge)->stickyModalFooter()
                ->createAnother(false)->modalSubmitActionLabel('Simpan kategori')
                ->successNotificationTitle('Kategori ditambahkan'),
        ];
    }
}
