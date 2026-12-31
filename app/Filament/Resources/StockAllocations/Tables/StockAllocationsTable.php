<?php

namespace App\Filament\Resources\StockAllocations\Tables;

use App\Filament\Resources\StockAllocations\Actions\ExportAllocationAction;
use App\Filament\Resources\StockAllocations\Pages\ListUploadAllocations;
use App\Filament\Resources\StockAllocations\StockAllocationResource;
use App\Models\BadanUsaha;
use App\Models\StockAllocation;
use App\Models\StockAllocationTransfer;
use App\Services\StockAllocationService;
use Carbon\CarbonInterface;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Enumerable;

class StockAllocationsTable
{
    public static function configure(Table $table): Table
    {
        $page = $table->getLivewire();
        $inside = $page instanceof ListUploadAllocations;
        $grouped = fn (StockAllocation $record): bool => ! $inside && $record->upload_id !== null;
        $locked = fn (StockAllocation $record): bool => $grouped($record)
            ? $record->uploadAllocations->contains('mutations_exists', true)
            : (bool) $record->mutations_exists;
        $returnIfEmpty = fn (): ?string => $inside && ! StockAllocation::where('upload_id', $page->uploadId)->exists()
            ? StockAllocationResource::getUrl()
            : null;
        $waiting = fn (StockAllocation $record): bool => $grouped($record)
            ? $record->pending_count === $record->company_count
            : $record->import_issue !== null;
        $sortTotal = fn (string $field): Closure => fn (Builder $query, string $direction): Builder => $inside
            ? $query->orderBy($field, $direction)
            : $query->orderByRaw("COALESCE(upload_totals.total_{$field}, stock_allocations.{$field}) ".($direction === 'desc' ? 'desc' : 'asc'));
        $match = function (Builder $query, Closure $condition) use ($inside): Builder {
            if ($inside) {
                return $query->where($condition);
            }

            return $query->where(fn (Builder $rows): Builder => $rows->where($condition)->orWhereHas('uploadAllocations', $condition));
        };

        return $table
            ->stackedOnMobile()
            ->searchPlaceholder($inside ? 'Cari nama atau kode usaha' : 'Cari file atau badan usaha')
            ->modifyQueryUsing(fn (Builder $query): Builder => self::allocationQuery($query, $inside ? $page->uploadId : null))
            ->checkIfRecordIsSelectableUsing(fn (StockAllocation $record): bool => ! $locked($record) && StockAllocationResource::canDelete($record))
            ->columns([
                ViewColumn::make('name')
                    ->label('File alokasi')
                    ->hidden($inside)
                    ->searchable()
                    ->view('filament.stock-allocations.upload-file'),

                TextColumn::make('company')
                    ->label('Badan usaha')
                    ->weight('medium')
                    ->tooltip(fn (StockAllocation $record): ?string => $grouped($record) ? null : $record->import_issue)
                    ->state(fn (StockAllocation $record): ?string => $grouped($record) ? $record->company_count.' badan usaha' : $record->badanUsaha?->nama)
                    ->description(fn (StockAllocation $record): string => $grouped($record)
                        ? $record->uploadAllocations->pluck('badanUsaha.kode')->filter()->sort()->implode(' · ')
                        : ($record->import_issue ?? $record->warehouse_count.' gudang · '.$record->sku_count.' SKU'))
                    ->wrap()
                    ->placeholder('—')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $match($query,
                        fn (Builder $rows): Builder => $rows->whereHas('badanUsaha', fn (Builder $companies): Builder => $companies
                            ->whereLike('nama', "%{$search}%")->orWhereLike('kode', "%{$search}%")))),

                TextColumn::make('sales_source')
                    ->label('Sumber penjualan')
                    ->toggleable(isToggledHiddenByDefault: ! $inside)
                    ->state(fn (StockAllocation $record): string => $grouped($record)
                        ? $record->uploadAllocations->map(fn (StockAllocation $row): string => $row->salesSource())->unique()->implode(' · ')
                        : $record->salesSource())
                    ->wrap()
                    ->description(fn (StockAllocation $record): ?string => $grouped($record)
                        ? $record->uploadAllocations->pluck('stock_date')->filter()->map(fn (CarbonInterface $date): string => 'Stok '.$date->format('d/m/Y'))->unique()->implode(' · ')
                        : ($record->stock_date ? 'Stok '.$record->stock_date->format('d/m/Y') : null)),

                TextColumn::make('status')
                    ->label('Status')
                    ->state(fn (StockAllocation $record): string => $grouped($record) && $record->pending_count
                        ? $record->pending_count.' menunggu data'
                        : ($record->import_issue ? 'Menunggu data' : 'Selesai'))
                    ->icon(fn (StockAllocation $record): string => ($record->pending_count ?? 0) || $record->import_issue ? 'heroicon-o-clock' : 'heroicon-m-check')
                    ->color('gray'),

                TextColumn::make('transfer_qty')
                    ->label('Transfer')
                    ->weight('semibold')
                    ->alignEnd()
                    ->formatStateUsing(fn (StockAllocation $record): string => $waiting($record) ? '—' : StockAllocationResource::units($record->total_transfer_qty ?? $record->transfer_qty))
                    ->description(function (StockAllocation $record) use ($waiting, $grouped): ?string {
                        if ($waiting($record)) {
                            return null;
                        }

                        $approved = $grouped($record) ? $record->uploadAllocations->sum('approved_count') : $record->approved_count;

                        return ($record->total_transfer_count ?? $record->transfer_count).' saran'.($approved ? ' · '.$approved.' disetujui' : '');
                    })
                    ->sortable(query: $sortTotal('transfer_qty')),

                TextColumn::make('po_qty_before')
                    ->label('PO awal')
                    ->alignEnd()
                    ->formatStateUsing(fn (StockAllocation $record): string => $waiting($record) ? '—' : StockAllocationResource::units($record->total_po_qty_before ?? $record->po_qty_before))
                    ->sortable(query: $sortTotal('po_qty_before')),

                TextColumn::make('po_qty_after')
                    ->label('Sisa PO')
                    ->alignEnd()
                    ->formatStateUsing(fn (StockAllocation $record): string => $waiting($record) ? '—' : StockAllocationResource::units($record->total_po_qty_after ?? $record->po_qty_after))
                    ->description(function (StockAllocation $record) use ($waiting): ?string {
                        if ($waiting($record)) {
                            return null;
                        }

                        $before = $record->total_po_qty_before ?? $record->po_qty_before;
                        $after = $record->total_po_qty_after ?? $record->po_qty_after;
                        $percent = $before > 0 ? round(100 * ($before - $after) / $before) : 0;

                        return $percent > 0 ? 'turun '.$percent.'%' : null;
                    })
                    ->weight('semibold')
                    ->sortable(query: $sortTotal('po_qty_after')),

                TextColumn::make('creator.name')
                    ->label('Diupload oleh')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('badan_usaha_id')
                    ->label('Badan usaha')
                    ->placeholder('Semua')
                    ->options(fn (): array => BadanUsaha::query()
                        ->when($inside, fn (Builder $query): Builder => $query->whereIn('id', StockAllocation::query()->select('badan_usaha_id')->where('upload_id', $page->uploadId)))
                        ->orderBy('nama')->pluck('nama', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => $query->when($data['value'] ?? null,
                        fn (Builder $query): Builder => $match($query, fn (Builder $rows): Builder => $rows->where('badan_usaha_id', $data['value']))))
                    ->native(),
                Filter::make('stock_date')
                    ->schema([DatePicker::make('date')->label('Tanggal stok')])
                    ->query(fn (Builder $query, array $data): Builder => $query->when($data['date'] ?? null,
                        fn (Builder $query, string $date): Builder => $match($query, fn (Builder $rows): Builder => $rows->whereDate('stock_date', $date)))),
            ], layout: FiltersLayout::AboveContent)
            ->filtersResetAction(fn (Action $action): Action => $action->label('Reset')->color('gray')->icon('heroicon-m-arrow-path'))
            ->filtersFormColumns(2)
            ->deferFilters(false)
            ->defaultSort('created_at', 'desc')
            ->recordActionsColumnLabel('Aksi')
            ->recordActions([
                ViewAction::make()
                    ->label('Lihat Detail')
                    ->tooltip($inside ? 'Lihat alokasi badan usaha' : 'Lihat detail alokasi')
                    ->url(fn (StockAllocation $record): string => $grouped($record)
                        ? StockAllocationResource::getUrl('upload', ['uploadId' => $record->upload_id])
                        : StockAllocationResource::getUrl('view', ['record' => $record]))
                    ->color('gray')
                    ->link(),
                ActionGroup::make([
                    ExportAllocationAction::make()->hidden(fn (StockAllocation $record): bool => $grouped($record) || $record->import_issue !== null),
                    DeleteAction::make('deleteUpload')
                        ->visible($grouped)
                        ->disabled($locked)
                        ->keyBindings([])
                        ->label(fn (StockAllocation $record): string => $locked($record) ? 'Terkunci oleh dokumen mutasi' : 'Hapus seluruh upload')
                        ->modalHeading('Hapus seluruh upload?')
                        ->modalDescription(fn (StockAllocation $record): string => 'Semua alokasi dan saran transfer untuk '.$record->company_count.' badan usaha di “'.$record->name.'” akan dihapus permanen, termasuk yang tidak tampil karena filter. Untuk menghapus satu badan usaha, buka Lihat Detail.')
                        ->modalSubmitActionLabel('Hapus seluruh upload')
                        ->modalCancelActionLabel('Batal')
                        ->using(fn (StockAllocation $record, StockAllocationService $service): bool => $service->deleteUpload($record))
                        ->successNotificationTitle('Seluruh alokasi dalam upload dihapus')
                        ->failureNotificationTitle('Upload tidak dihapus. Periksa dokumen mutasi.'),
                    DeleteAction::make()
                        ->label('Hapus alokasi')
                        ->modalHeading('Hapus alokasi ini?')
                        ->modalDescription(fn (StockAllocation $record): string => 'Alokasi dan saran transfer '.($record->badanUsaha?->nama ?? '').' di “'.$record->name.'” akan dihapus permanen.')
                        ->modalSubmitActionLabel('Hapus alokasi')
                        ->modalCancelActionLabel('Batal')
                        ->successRedirectUrl($returnIfEmpty)
                        ->hidden(fn (StockAllocation $record): bool => $grouped($record) || (bool) $record->mutations_exists),
                ])
                    ->label('Aksi')
                    ->color('gray')
                    ->tooltip('Aksi lainnya')
                    ->icon('heroicon-m-ellipsis-vertical'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    $inside
                        ? DeleteBulkAction::make()
                            ->label('Hapus alokasi terpilih')
                            ->modalHeading('Hapus alokasi terpilih?')
                            ->modalDescription('Hanya alokasi dan saran transfer badan usaha yang dipilih yang akan dihapus permanen.')
                            ->successRedirectUrl($returnIfEmpty)
                        : DeleteBulkAction::make()
                            ->label('Hapus upload terpilih')
                            ->modalHeading('Hapus seluruh isi upload terpilih?')
                            ->modalDescription(fn (Enumerable $records): string => $records->count().' upload dipilih. Alokasi dan saran transfer semua badan usaha di setiap upload tersebut akan dihapus permanen, termasuk yang tidak tampil karena filter.')
                            ->modalSubmitActionLabel('Hapus upload terpilih')
                            ->modalCancelActionLabel('Batal')
                            ->using(function (DeleteBulkAction $action, Enumerable $records, StockAllocationService $service) use ($grouped): void {
                                foreach ($records as $record) {
                                    $deleted = $grouped($record) ? $service->deleteUpload($record) : $record->delete();
                                    if (! $deleted) {
                                        $action->reportBulkProcessingFailure();
                                    }
                                }
                            }),
                ]),
            ]);
    }

    private static function allocationQuery(Builder $query, ?string $uploadId): Builder
    {
        $approved = ['transfers as approved_count' => fn (Builder $query): Builder => $query->where('status', StockAllocationTransfer::STATUS_APPROVED)];
        $query->with('badanUsaha')->withCount($approved)->withExists('mutations');
        if ($uploadId !== null) {
            return $query->where('upload_id', $uploadId);
        }

        $totals = StockAllocation::query()->whereNotNull('upload_id')
            ->selectRaw('MIN(id) AS first_id, COUNT(*) AS company_count, COUNT(import_issue) AS pending_count')
            ->selectRaw('SUM(transfer_qty) AS total_transfer_qty, SUM(transfer_count) AS total_transfer_count')
            ->selectRaw('SUM(po_qty_before) AS total_po_qty_before, SUM(po_qty_after) AS total_po_qty_after')
            ->groupBy('upload_id');

        return $query->leftJoinSub($totals, 'upload_totals', 'stock_allocations.id', '=', 'upload_totals.first_id')
            ->where(fn (Builder $rows): Builder => $rows->whereNull('upload_id')->orWhereNotNull('upload_totals.first_id'))
            ->addSelect('upload_totals.*')
            ->with(['uploadAllocations' => fn (HasMany $rows): HasMany => $rows->with('badanUsaha')->withCount($approved)->withExists('mutations')]);
    }
}
