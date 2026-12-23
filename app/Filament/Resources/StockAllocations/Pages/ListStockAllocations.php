<?php

namespace App\Filament\Resources\StockAllocations\Pages;

use App\Filament\Resources\StockAllocations\StockAllocationResource;
use App\Models\BadanUsaha;
use App\Models\StockAllocation;
use App\Services\StockAllocationService;
use Exception;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Grid;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Storage;

class ListStockAllocations extends ListRecords
{
    protected static string $resource = StockAllocationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('upload')
                ->label('Upload Data Stok')
                ->icon('heroicon-m-arrow-up-tray')
                ->visible(fn (): bool => auth()->user()?->can('create', StockAllocation::class) ?? false)
                ->modalHeading('Hitung Alokasi Stok')
                ->modalDescription('Upload laporan stok ERP ([XRSTOK02] atau Mast, Items per Gudang): angka laku diambil otomatis dari laporan penjualan terakhir di Laporan Penjualan CSA. File DOS (tab "Data") juga masih bisa.')
                ->modalWidth(Width::Large)
                ->modalSubmitActionLabel('Hitung')
                ->schema([
                    Select::make('badan_usaha_id')
                        ->label('Badan Usaha')
                        ->options(fn (): array => BadanUsaha::query()
                            ->where('is_active', true)
                            ->orderBy('nama')
                            ->pluck('nama', 'id')
                            ->all())
                        ->placeholder('Pilih badan usaha')
                        ->searchable()
                        ->preload()
                        ->required(),
                    FileUpload::make('file')
                        ->label('File stok (.xlsx)')
                        ->disk('local')
                        ->directory('stock-allocation-imports')
                        ->acceptedFileTypes([
                            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                            'application/octet-stream',
                            'application/zip',
                        ])
                        ->maxSize(51200)
                        ->storeFileNamesIn('file_name')
                        ->required(),
                    Toggle::make('use_brand_targets')
                        ->label('Gunakan Master Target DOS per Brand')
                        ->helperText('Jika aktif, setiap brand memakai target dari menu Master Target DOS. Angka di bawah dipakai sebagai default untuk brand yang belum diatur.')
                        ->default(true),
                    Grid::make(2)->schema([
                        TextInput::make('target_dos')
                            ->label('Target DOS Default')
                            ->numeric()
                            ->integer()
                            ->minValue(7)
                            ->maxValue(180)
                            ->suffix('hari')
                            ->default(40)
                            ->required(),
                        TextInput::make('min_transfer_qty')
                            ->label('Transfer minimal')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->suffix('unit')
                            ->default(2)
                            ->required(),
                    ]),
                ])
                // File DOS berisi ratusan baris, jadi dihitung langsung (±1 detik) tanpa antrean
                ->action(function (array $data): void {
                    $path = Storage::disk('local')->path($data['file']);
                    $fileName = $data['file_name'] ?? basename($data['file']);

                    try {
                        $allocation = app(StockAllocationService::class)->import(
                            $path,
                            pathinfo($fileName, PATHINFO_FILENAME),
                            $fileName,
                            (int) $data['target_dos'],
                            (int) $data['min_transfer_qty'],
                            auth()->id(),
                            (bool) ($data['use_brand_targets'] ?? true),
                            filled($data['badan_usaha_id'] ?? null) ? (int) $data['badan_usaha_id'] : null,
                        );
                    } catch (Exception $exception) {
                        Notification::make()
                            ->title('File tidak bisa dibaca')
                            ->body($exception->getMessage())
                            ->danger()
                            ->send();

                        return;
                    } finally {
                        Storage::disk('local')->delete($data['file']);
                    }

                    Notification::make()
                        ->title('Alokasi selesai dihitung')
                        ->body($allocation->transfer_count.' saran transfer ('.StockAllocationResource::units($allocation->transfer_qty).')')
                        ->success()
                        ->send();

                    $this->redirect(StockAllocationResource::getUrl('view', ['record' => $allocation]));
                }),
        ];
    }
}
