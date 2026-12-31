<?php

namespace App\Filament\Resources\StockAllocations\Pages;

use App\Filament\Resources\StockAllocations\Actions\ExportAllocationAction;
use App\Filament\Resources\StockAllocations\StockAllocationResource;
use App\Models\StockAllocation;
use App\Models\StockAllocationTransfer;
use App\Services\StockAllocationService;
use App\Services\StockMutationService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Support\Enums\IconPosition;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\On;

/**
 * @property StockAllocation $record
 */
class ViewStockAllocation extends ViewRecord
{
    protected static string $resource = StockAllocationResource::class;

    #[On('stock-allocation-updated')]
    public function refreshSummary(): void
    {
        $this->record->refresh();
    }

    /**
     * Cukup tab Saran Transfer, Per Gudang & Dokumen Mutasi: total unit & PO sudah ada di daftar Alokasi Stok.
     */
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->getRelationManagersContentComponent(),
        ]);
    }

    public function getTitle(): string|Htmlable
    {
        return 'Alokasi Stok';
    }

    /**
     * Nama file bisa sangat panjang, jadi tidak ditampilkan di header (tetap terlihat di daftar Alokasi Stok).
     */
    public function getSubheading(): Htmlable
    {
        $record = $this->record;

        if ($record->import_issue !== null) {
            return new HtmlString(e($record->badanUsaha?->nama.' · Menunggu data · '.$record->import_issue.' Upload ulang setelah diperbaiki.'));
        }

        $hasCustomBrandTargets = (bool) ($record->use_brand_targets ?? false)
            && $record->lines()->whereNotNull('target_dos')->where('target_dos', '!=', $record->target_dos)->exists();

        return view('filament.stock-allocations.summary', [
            'company' => $record->badanUsaha?->nama,
            'stockDate' => $record->usesStockReport() ? 'stok '.$record->stock_date->format('d/m/Y') : $record->created_at?->format('d/m/Y H:i'),
            'salesPeriod' => $record->sales_start && $record->sales_end
                ? 'laku '.$record->sales_start->format('d/m').'–'.$record->sales_end->format('d/m/Y').' ('.((int) $record->sales_start->diffInDays($record->sales_end) + 1).' hari)'
                : ($record->sales_import_id ? 'periode CSA tidak tercantum · asumsi 30 hari' : null),
            'scope' => ($record->sales_sheet ? 'Tab '.$record->sales_sheet : $record->salesSource()).' · '.$record->warehouse_count.' gudang · '.$record->sku_count.' SKU · '
                .($hasCustomBrandTargets ? 'target DOS per brand' : 'target stok cukup '.$record->target_dos.' hari')
                .($record->direct_transfer ? ' · Langsung antar gudang' : ''),
        ]);
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            StockAllocationResource::getUrl() => 'Alokasi Stok',
            ...($this->record->upload_id ? [
                StockAllocationResource::getUrl('upload', ['uploadId' => $this->record->upload_id]) => 'Semua badan usaha',
            ] : []),
            'Detail',
        ];
    }

    protected function getHeaderActions(): array
    {
        $approveAll = Action::make('approveAll')
            ->label('Setujui Semua Saran')
            ->visible(fn (): bool => (auth()->user()?->can('update', $this->record) ?? false)
                && $this->record->transfers()->where('status', StockAllocationTransfer::STATUS_PENDING)->exists())
            ->requiresConfirmation()
            ->modalHeading('Setujui Semua Saran Transfer')
            ->modalDescription(fn (): string => 'Apakah Anda yakin ingin menyetujui seluruh '.$this->record->transfers()->where('status', StockAllocationTransfer::STATUS_PENDING)->count().' saran transfer yang belum diputuskan?')
            ->modalSubmitActionLabel('Ya, Setujui Semua')
            ->action(function (): void {
                $pending = $this->record->transfers()->where('status', StockAllocationTransfer::STATUS_PENDING)->get();
                app(StockAllocationService::class)->decide($this->record, $pending, StockAllocationTransfer::STATUS_APPROVED, auth()->id());

                Notification::make()
                    ->title($pending->count().' saran transfer berhasil disetujui')
                    ->success()
                    ->send();

                $this->record->refresh();
                $this->dispatch('stock-allocation-updated');
            });

        $createMutations = Action::make('createMutations')
            ->label('Buat Dokumen Mutasi')
            ->visible(fn (): bool => (auth()->user()?->can('update', $this->record) ?? false)
                && $this->record->transfers()->where('status', StockAllocationTransfer::STATUS_APPROVED)->whereNull('stock_mutation_id')->exists())
            ->requiresConfirmation()
            ->modalHeading('Buat Dokumen Mutasi')
            ->modalDescription('Saran yang sudah disetujui dikelompokkan per rute gudang. Setelah masuk dokumen, saran tersebut tidak bisa diubah lagi.')
            ->modalSubmitActionLabel('Buat')
            ->action(function (): void {
                $mutations = app(StockMutationService::class)->createFromApproved($this->record, auth()->id());

                Notification::make()
                    ->title($mutations->count().' dokumen mutasi dibuat')
                    ->body($mutations->pluck('number')->implode(', '))
                    ->success()
                    ->send();

                $this->redirect(StockAllocationResource::getUrl('view', ['record' => $this->record, 'relation' => 2]));
            });

        $prioritizeMutations = $createMutations->isVisible();

        return [
            $createMutations,
            ...($prioritizeMutations ? [] : [$approveAll]),
            ActionGroup::make([
                ...($prioritizeMutations ? [$approveAll->icon('heroicon-o-check-badge')] : []),
                ExportAllocationAction::make()->label('Ekspor Excel'),
                Action::make('howItWorks')
                    ->label('Cara Hitung')
                    ->icon('heroicon-o-information-circle')
                    ->modalHeading('Cara Hitung Alokasi Stok')
                    ->modalContent(fn (): HtmlString => $this->explanation())
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup')
                    ->modalWidth(Width::Large),

                // Sudah ada dokumen mutasi: saran tidak dihitung ulang supaya dokumennya tetap cocok
                Action::make('recalculate')
                    ->label('Hitung Ulang')
                    ->icon('heroicon-o-arrow-path')
                    ->visible(fn (): bool => ! $this->record->import_issue && (auth()->user()?->can('update', $this->record) ?? false) && ! $this->record->mutations()->exists())
                    ->modalHeading('Hitung Ulang Alokasi')
                    ->modalDescription('Saran transfer dihitung ulang dari data yang sama. Persetujuan sebelumnya ikut direset.')
                    ->modalWidth(Width::Medium)
                    ->modalSubmitActionLabel('Hitung Ulang')
                    ->fillForm(fn (): array => [
                        'use_brand_targets' => (bool) ($this->record->use_brand_targets ?? true),
                        'target_dos' => $this->record->target_dos,
                        'min_transfer_qty' => $this->record->min_transfer_qty,
                    ])
                    ->schema([
                        Toggle::make('use_brand_targets')
                            ->label('Gunakan Master Target DOS per Brand')
                            ->helperText('Jika aktif, setiap brand memakai target dari Master Target DOS. Angka di bawah jadi default.'),
                        Grid::make(2)->schema([
                            TextInput::make('target_dos')
                                ->label('Target DOS Default')
                                ->numeric()
                                ->integer()
                                ->minValue(7)
                                ->maxValue(180)
                                ->suffix('hari')
                                ->required(),
                            TextInput::make('min_transfer_qty')
                                ->label('Transfer minimal')
                                ->numeric()
                                ->integer()
                                ->minValue(1)
                                ->suffix('unit')
                                ->required(),
                        ]),
                    ])
                    ->action(function (array $data): void {
                        $this->record->update([
                            'use_brand_targets' => (bool) ($data['use_brand_targets'] ?? true),
                            'target_dos' => (int) $data['target_dos'],
                            'min_transfer_qty' => (int) $data['min_transfer_qty'],
                        ]);

                        app(StockAllocationService::class)->allocate($this->record);

                        Notification::make()
                            ->title('Alokasi dihitung ulang')
                            ->success()
                            ->send();

                        $this->redirect(StockAllocationResource::getUrl('view', ['record' => $this->record]));
                    }),

                // Sudah ada dokumen mutasi: tidak bisa dihapus (lihat StockAllocation::booted)
                ActionGroup::make([
                    DeleteAction::make()
                        ->label('Hapus Alokasi')
                        ->modalHeading('Hapus alokasi stok?')
                        ->modalDescription('Data alokasi dan semua saran transfernya akan dihapus permanen.')
                        ->modalSubmitActionLabel('Hapus Alokasi')
                        ->modalCancelActionLabel('Batal')
                        ->hidden(fn (): bool => $this->record->mutations()->exists()),
                ])->dropdown(false),
            ])
                ->label('Lainnya')
                ->icon('heroicon-m-chevron-down')
                ->iconPosition(IconPosition::After)
                ->button()
                ->color('gray'),
        ];
    }

    /**
     * Penjelasan singkat rumus & aturan yang dipakai hitungan ini (gaya sebaris supaya tidak perlu build CSS).
     */
    private function explanation(): HtmlString
    {
        $record = $this->record;
        $target = $record->target_dos;

        $sources = $record->usesStockReport()
            ? 'Stok dari laporan stok ERP per '.$record->stock_date->format('d/m/Y').'. Laku dari '.$record->salesSource().' '
                .($record->sales_start && $record->sales_end ? $record->sales_start->format('d/m/Y').' – '.$record->sales_end->format('d/m/Y') : 'terakhir')
                .'. Barang di gudang transit (#HPM…) dihitung sebagai incoming depo tujuannya. '
                .($record->direct_transfer ? 'HP &amp; tablet dihitung berdasarkan kode gudang tanpa syarat region.' : 'Hanya HP &amp; tablet di gudang yang punya region di Pemetaan Gudang.')
            : 'Stok, laku 30 hari, dan incoming dari file DOS yang di-upload.';

        $targetNote = ($record->use_brand_targets ?? false)
            ? 'target DOS masing-masing brand di <b>Master Target DOS</b> (default '.$target.' hari jika brand belum diatur)'
            : $target.' hari';

        $points = [
            '<b>Data.</b> '.$sources,
            '<b>Laku per hari</b> = jumlah terjual ÷ jumlah hari periode penjualan.',
            '<b>Target DOS.</b> Menggunakan '.$targetNote.'.',
            '<b>DOS</b> = stok ÷ laku per hari, artinya stok cukup untuk berapa hari. ≤ 7 hari KRITIS, di bawah target KURANG TARGET, memenuhi target AMAN, lebih dari target BERLEBIH.',
            '<b>Kebutuhan</b> gudang = target DOS × laku per hari − stok − incoming.',
            '<b>Bisa dikirim</b> = stok fisik − target DOS × laku per hari. Incoming tidak dihitung supaya gudang pengirim tidak kosong kalau barang di jalan terlambat. Barang yang tidak laku di suatu gudang bisa dikirim semuanya.',
            $record->direct_transfer
                ? '<b>Langsung antar gudang.</b> Gudang paling kritis dilayani lebih dulu dari gudang yang punya stok berlebih untuk SKU yang sama dalam satu badan usaha. Transfer boleh lintas region.'
                : '<b>Urutan.</b> Gudang paling kritis dilayani lebih dulu dari gudang yang berlebih di region yang sama, lalu dari gudang PUSAT. PUSAT bisa mengirim ke dan menerima dari semua region.',
            '<b>Minimal</b> '.$record->min_transfer_qty.' unit per saran. Kekurangan yang tidak tertutup transfer menjadi <b>Sisa PO</b>.',
        ];

        return new HtmlString('<ul style="display:grid;gap:10px;margin:0;padding-left:18px;list-style:disc;font-size:14px;line-height:1.5">'
            .implode('', array_map(fn (string $point): string => '<li>'.$point.'</li>', $points))
            .'</ul>');
    }
}
