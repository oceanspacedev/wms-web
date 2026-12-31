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
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class ListStockAllocations extends ListRecords
{
    protected static string $resource = StockAllocationResource::class;

    protected static ?string $breadcrumb = 'Riwayat upload';

    /** @var array<string, mixed> */
    #[Locked]
    public array $warehousePreview = [];

    public function checkWarehousePreview(StockAllocationService $service): void
    {
        $key = $this->warehousePreview['pending'] ?? null;
        if (! $key || $this->getMountedAction()?->getName() !== 'upload') {
            return;
        }

        Gate::authorize('create', StockAllocation::class);
        try {
            $this->warehousePreview = $service->pollPreview($key);
            if (! isset($this->warehousePreview['pending'])) {
                $this->mountedActions[0]['data']['warehouse_regions'] = array_fill_keys(array_keys($this->warehousePreview['rows'] ?? []), null);
            }
        } catch (Exception $exception) {
            $this->warehousePreview = ['error' => $exception->getMessage()];
        }
    }

    private function waitingForWorkbook(): bool
    {
        return isset($this->warehousePreview['pending']) || isset($this->warehousePreview['error']);
    }

    protected function getHeaderActions(): array
    {
        $preview = function (Get $get, Set $set, StockAllocationService $service): void {
            $this->warehousePreview = [];
            $set('warehouse_regions', []);
            $file = $get('file');
            if (! $file instanceof TemporaryUploadedFile || $file->getSize() > 51200 * 1024) {
                return;
            }

            try {
                $this->warehousePreview = $service->previewRegions(
                    $file->getRealPath(),
                    filled($get('badan_usaha_id')) ? (int) $get('badan_usaha_id') : null,
                );
                $set('warehouse_regions', array_fill_keys(array_keys($this->warehousePreview['rows'] ?? []), null));
            } catch (Exception $exception) {
                $this->warehousePreview = ['error' => $exception->getMessage()];
            }
        };

        return [
            Action::make('upload')
                ->label('Upload Data Stok')
                ->icon('heroicon-m-arrow-up-tray')
                ->visible(fn (): bool => auth()->user()?->can('create', StockAllocation::class) ?? false)
                ->modalHeading('Hitung Alokasi Stok')
                ->modalDescription('Upload satu Excel untuk beberapa badan usaha. Penjualan diambil dari tab pasangan di file yang sama. Jika kosong, sistem mencari laporan CSA badan usaha tersebut.')
                ->modalWidth(Width::ThreeExtraLarge)
                ->modalSubmitActionLabel('Simpan & Hitung Alokasi')
                ->modalSubmitAction(fn (Action $action): Action => $action->disabled($this->waitingForWorkbook()))
                ->schema([
                    FileUpload::make('file')
                        ->label('File stok atau stok dan penjualan (.xlsx)')
                        ->disk('local')
                        ->preventFilePathTampering()
                        ->storeFiles(false)
                        ->acceptedFileTypes([
                            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                            'application/octet-stream',
                            'application/zip',
                        ])
                        ->maxSize(51200)
                        ->live()
                        ->afterStateUpdated($preview)
                        ->helperText('Setelah file diunggah, sistem memeriksa gudang stok dan penjualan HP/tablet.')
                        ->required(),
                    Select::make('badan_usaha_id')
                        ->label('Badan Usaha')
                        ->options(fn (): array => BadanUsaha::query()
                            ->where('is_active', true)
                            ->orderBy('nama')
                            ->pluck('nama', 'id')
                            ->all())
                        ->placeholder('Otomatis · semua badan usaha di file')
                        ->helperText('Kosongkan untuk menghitung setiap badan usaha secara terpisah. Wajib untuk file DOS (tab Data).')
                        ->live()
                        ->afterStateUpdated($preview)
                        ->searchable()
                        ->preload(),
                    Toggle::make('direct_transfer')
                        ->label('Langsung antar gudang')
                        ->helperText('Cocokkan SKU yang sama dari gudang berlebih ke gudang yang membutuhkan dalam satu badan usaha. Matikan untuk membatasi transfer per region.')
                        ->default(true)
                        ->live()
                        ->visible(fn (): bool => ! isset($this->warehousePreview['message'])),
                    ViewField::make('warehouse_regions')
                        ->view('filament.stock-allocations.warehouse-regions', fn (Get $get): array => [
                            'preview' => $get('direct_transfer') && isset($this->warehousePreview['rows'])
                                ? ['message' => 'File siap dihitung. Kode gudang bisa langsung digunakan tanpa mengisi region.']
                                : $this->warehousePreview,
                        ])
                        ->default([])
                        ->rule('array')
                        ->visible(fn (Get $get): bool => filled($get('file')) && $this->warehousePreview !== []),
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
                ->action(function (array $data, StockAllocationService $service, Action $action): void {
                    if ($this->waitingForWorkbook()) {
                        $action->halt();
                    }

                    $file = $data['file'];
                    if (! $file instanceof TemporaryUploadedFile) {
                        Notification::make()->title('Pilih file Excel yang akan diunggah.')->danger()->send();
                        $action->halt();
                    }

                    try {
                        ['allocations' => $allocations, 'warnings' => $warnings] = $service->importWorkbook(
                            $file->getRealPath(),
                            $file->getClientOriginalName(),
                            (int) $data['target_dos'],
                            (int) $data['min_transfer_qty'],
                            auth()->id(),
                            (bool) ($data['use_brand_targets'] ?? true),
                            filled($data['badan_usaha_id'] ?? null) ? (int) $data['badan_usaha_id'] : null,
                            $data['warehouse_regions'] ?? [],
                            directTransfer: (bool) ($data['direct_transfer'] ?? false),
                        );
                    } catch (Exception $exception) {
                        Notification::make()
                            ->title('Alokasi belum dapat dihitung')
                            ->body($exception->getMessage())
                            ->danger()
                            ->send();

                        $action->halt();
                    }
                    $file->delete();
                    $this->warehousePreview = [];

                    $pending = collect($allocations)->whereNotNull('import_issue')->count();
                    if (count($allocations) > 1 || $pending || $warnings !== []) {
                        $summary = (count($allocations) - $pending).' alokasi selesai dihitung';
                        if ($pending) {
                            $summary .= ' · '.$pending.' menunggu data';
                        }
                        $notification = Notification::make()->title($summary);
                        if ($pending || $warnings !== []) {
                            $notification->warning()->persistent()
                                ->body(implode(' ', [...$warnings, 'Periksa keterangan di daftar, lalu upload ulang untuk badan usaha yang perlu diperbaiki.']));
                        } else {
                            $notification->success();
                        }
                        $notification->send();
                        $this->redirect($allocations[0]->upload_id && StockAllocationResource::canView($allocations[0])
                            ? StockAllocationResource::getUrl('upload', ['uploadId' => $allocations[0]->upload_id])
                            : StockAllocationResource::getUrl());

                        return;
                    }

                    $allocation = $allocations[0];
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
