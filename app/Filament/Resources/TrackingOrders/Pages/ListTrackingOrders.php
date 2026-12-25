<?php

namespace App\Filament\Resources\TrackingOrders\Pages;

use App\Filament\Resources\TrackingOrders\TrackingOrderResource;
use App\Jobs\ExportTrackingOrdersJob;
use App\Models\TrackingOrder;
use App\Services\TrackingOrderExporter;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\Exports\Models\Export;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Builder;

class ListTrackingOrders extends ListRecords
{
    protected static string $resource = TrackingOrderResource::class;

    /**
     * Status pasangan dengan Data Pengiriman (TrackingOrder::MATCH_*). "Perlu ditindak" = menunggu upload laporan
     * tidak akan menyelesaikannya: pasangan diragukan, badan usahanya ambigu, atau No SJ tidak ditemukan.
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        // Semua tab berangka supaya jumlahnya bisa dicocokkan dengan total tabel
        $count = fn (string ...$statuses): int => TrackingOrderResource::getEloquentQuery()
            ->when($statuses !== [], fn (Builder $query): Builder => $query->matchStatus(...$statuses))
            ->count();

        return [
            'semua' => Tab::make('Semua')
                ->badge(fn (): int => $count())
                ->badgeColor('gray'),
            'perlu_ditindak' => Tab::make('Perlu ditindak')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->matchStatus(...TrackingOrder::MATCH_NEEDS_ACTION))
                ->badge(fn (): int => $count(...TrackingOrder::MATCH_NEEDS_ACTION))
                ->badgeColor('danger'),
            'menunggu' => Tab::make('Menunggu data')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->matchStatus(TrackingOrder::MATCH_WAITING))
                ->badge(fn (): int => $count(TrackingOrder::MATCH_WAITING))
                ->badgeColor('gray'),
            'cocok' => Tab::make('Berpasangan')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->matchStatus(TrackingOrder::MATCH_MATCHED))
                ->badge(fn (): int => $count(TrackingOrder::MATCH_MATCHED))
                ->badgeColor('success'),
            'bukan_csa' => Tab::make('Bukan CSA')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->matchStatus(TrackingOrder::MATCH_NON_CSA))
                ->badge(fn (): int => $count(TrackingOrder::MATCH_NON_CSA))
                ->badgeColor('info'),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            // Mengikuti filter, pencarian & urutan tabel yang sedang dipakai; foto membuat prosesnya di belakang layar
            Action::make('export')
                ->label('Export Excel')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->modalHeading('Export Surat Jalan')
                ->modalDescription(function (): string {
                    $count = $this->getFilteredTableQuery()->count();
                    $photos = $count > TrackingOrderExporter::SHARP_PHOTO_LIMIT
                        ? ' Karena lebih dari '.TrackingOrderExporter::SHARP_PHOTO_LIMIT.', fotonya dibuat kecil supaya file tetap ringan. Saring per periode atau depo bila perlu foto yang tajam.'
                        : '';

                    return number_format($count, 0, ',', '.')." surat jalan sesuai filter tabel akan diekspor beserta foto nota & penerima.{$photos} File diproses di belakang layar; tombol Download muncul di notifikasi lonceng.";
                })
                ->modalWidth(Width::Medium)
                ->modalSubmitActionLabel('Export')
                ->action(function (): void {
                    $ids = $this->getFilteredSortedTableQuery()->pluck('tracking_orders.id')->map(fn ($id): int => (int) $id)->all();

                    if ($ids === []) {
                        Notification::make()->title('Tidak ada surat jalan untuk diekspor')->warning()->send();

                        return;
                    }

                    $export = new Export;
                    $export->forceFill([
                        'user_id' => auth()->id(),
                        'exporter' => TrackingOrderExporter::class,
                        'total_rows' => count($ids),
                        // File berisi foto penerima: jangan di disk publik
                        'file_disk' => config('filament.default_filesystem_disk') === 'public' ? 'local' : config('filament.default_filesystem_disk'),
                        'file_name' => 'surat-jalan-'.now()->format('Y-m-d-His'),
                    ])->save();

                    ExportTrackingOrdersJob::dispatch($export, $ids);

                    Notification::make()
                        ->title('Export dimulai')
                        ->body('Tombol Download muncul di notifikasi lonceng setelah file selesai dibuat.')
                        ->success()
                        ->send();
                }),

            CreateAction::make(),
        ];
    }
}
