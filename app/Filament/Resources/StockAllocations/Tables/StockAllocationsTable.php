<?php

namespace App\Filament\Resources\StockAllocations\Tables;

use App\Filament\Resources\StockAllocations\Actions\ExportAllocationAction;
use App\Filament\Resources\StockAllocations\StockAllocationResource;
use App\Models\StockAllocation;
use App\Models\StockAllocationTransfer;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class StockAllocationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->stackedOnMobile()
            ->searchPlaceholder('Cari alokasi atau badan usaha')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->withCount([
                    'transfers as approved_count' => fn (Builder $query): Builder => $query->where('status', StockAllocationTransfer::STATUS_APPROVED),
                ])
                ->withExists('mutations'))
            ->columns([
                TextColumn::make('name')
                    ->label('Nama alokasi')
                    ->searchable()
                    ->weight('semibold')
                    ->wrap()
                    ->description(fn (StockAllocation $record): ?string => $record->created_at?->format('d/m/Y · H:i')),

                TextColumn::make('badanUsaha.nama')
                    ->label('Badan usaha')
                    ->description(fn (StockAllocation $record): string => $record->warehouse_count.' gudang · '.$record->sku_count.' SKU')
                    ->wrap()
                    ->placeholder('—')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('transfer_qty')
                    ->label('Transfer')
                    ->alignEnd()
                    ->formatStateUsing(fn ($state): string => StockAllocationResource::units($state))
                    ->description(fn (StockAllocation $record): string => $record->transfer_count.' saran · '.$record->approved_count.' disetujui')
                    ->sortable(),

                TextColumn::make('po_qty_before')
                    ->label('PO awal')
                    ->alignEnd()
                    ->formatStateUsing(fn ($state): string => StockAllocationResource::units($state))
                    ->sortable(),

                TextColumn::make('po_qty_after')
                    ->label('Sisa PO')
                    ->alignEnd()
                    ->formatStateUsing(fn ($state): string => StockAllocationResource::units($state))
                    ->description(fn (StockAllocation $record): ?string => $record->poReductionPercent() > 0 ? 'turun '.$record->poReductionPercent().'%' : null)
                    ->weight('semibold')
                    ->sortable(),

                TextColumn::make('creator.name')
                    ->label('Diupload oleh')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('badan_usaha_id')
                    ->label('Badan Usaha')
                    ->relationship('badanUsaha', 'nama', fn (Builder $query): Builder => $query->where('is_active', true)->orderBy('nama'))
                    ->searchable()
                    ->preload(),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordActionsColumnLabel('Aksi')
            ->recordActions([
                ViewAction::make()
                    ->label('Lihat Detail')
                    ->icon(null)
                    ->link(),
                ActionGroup::make([
                    ExportAllocationAction::make(),
                    // Sudah ada dokumen mutasi: tidak bisa dihapus (lihat StockAllocation::booted)
                    DeleteAction::make()
                        ->hidden(fn (StockAllocation $record): bool => (bool) $record->mutations_exists),
                ])
                    ->label('Aksi')
                    ->color('gray')
                    ->tooltip('Aksi lainnya')
                    ->icon('heroicon-m-ellipsis-vertical'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    // Yang sudah punya dokumen mutasi ditolak per data dan dilaporkan gagal
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
