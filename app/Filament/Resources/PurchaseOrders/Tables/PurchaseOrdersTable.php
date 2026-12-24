<?php

namespace App\Filament\Resources\PurchaseOrders\Tables;

use App\Filament\Resources\PurchaseOrders\Actions\ArsipPurchaseOrderActions;
use App\Filament\Resources\PurchaseOrders\PurchaseOrderResource;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderArsipLink;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class PurchaseOrdersTable
{
    /**
     * @var array<string, string>
     */
    public const ARSIP_STATUS_LABELS = [
        PurchaseOrder::ARSIP_STATUS_NONE => 'Belum pilih PO',
        PurchaseOrderArsipLink::STATUS_PENDING => 'Menunggu',
        PurchaseOrderArsipLink::STATUS_SENT => 'Terkirim',
        PurchaseOrderArsipLink::STATUS_FAILED => 'Gagal',
    ];

    /**
     * @var array<string, string>
     */
    public const ARSIP_STATUS_COLORS = [
        PurchaseOrder::ARSIP_STATUS_NONE => 'gray',
        PurchaseOrderArsipLink::STATUS_PENDING => 'warning',
        PurchaseOrderArsipLink::STATUS_SENT => 'success',
        PurchaseOrderArsipLink::STATUS_FAILED => 'danger',
    ];

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('arsipLinks'))
            ->columns([
                TextColumn::make('no_do')
                    ->label('No. DO')
                    ->weight('bold')
                    ->copyable()
                    ->searchable()
                    ->sortable()
                    ->placeholder('-'),

                TextColumn::make('no_po')
                    ->label('No. PO')
                    ->searchable()
                    ->sortable()
                    ->copyable()
                    ->placeholder('Belum dicocokkan'),

                TextColumn::make('tanggal_do')
                    ->label('Tgl DO')
                    ->date('d/m/Y')
                    ->sortable()
                    ->placeholder('-'),

                TextColumn::make('nama_supplier')
                    ->label('Supplier')
                    ->searchable()
                    ->sortable()
                    ->limit(25)
                    ->tooltip(fn ($record) => $record->nama_supplier),

                TextColumn::make('nama_gudang')
                    ->label('Gudang Tujuan')
                    ->badge()
                    ->color('info')
                    ->searchable()
                    ->sortable()
                    ->placeholder('-'),

                TextColumn::make('tanggal_datang')
                    ->label('Tgl Datang')
                    ->date('d/m/Y')
                    ->sortable()
                    ->placeholder('-'),

                TextColumn::make('qty_koli')
                    ->label('Koli')
                    ->numeric()
                    ->sortable(),

                TextColumn::make('qty_unit')
                    ->label('Unit')
                    ->numeric()
                    ->sortable(),

                TextColumn::make('total_nominal')
                    ->label('Total Nilai')
                    ->money('IDR', locale: 'id')
                    ->sortable()
                    ->placeholder('-'),

                TextColumn::make('status_penerimaan')
                    ->label('Status Penerimaan')
                    ->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        'Lengkap' => 'success',
                        'Kurang' => 'warning',
                        'Rusak' => 'danger',
                        default => 'gray',
                    })
                    ->sortable(),

                TextColumn::make('arsip_status')
                    ->label('Arsip SCM')
                    ->state(fn (PurchaseOrder $record): string => $record->arsipStatus())
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::ARSIP_STATUS_LABELS[$state])
                    ->color(fn (string $state): string => self::ARSIP_STATUS_COLORS[$state])
                    ->description(fn (PurchaseOrder $record): ?string => $record->arsipErrors())
                    ->extraHeaderAttributes(['style' => 'min-width: 16rem'])
                    ->wrap(),

                TextColumn::make('status_verifikasi_finance')
                    ->label('Verifikasi Finance')
                    ->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        'Disetujui', 'Selesai' => 'success',
                        'Menunggu Pemeriksaan' => 'warning',
                        'Ditolak' => 'danger',
                        default => 'gray',
                    })
                    ->sortable(),

                ViewColumn::make('foto_penerimaan')
                    ->label('Foto Penerimaan')
                    ->view('filament.purchase-orders.photos', ['compact' => true])
                    ->disabledClick()
                    ->toggleable(),

                TextColumn::make('nama_kurir_ekspedisi')
                    ->label('Kurir / Ekspedisi')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('no_resi')
                    ->label('No. Resi')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('penerima_gudang')
                    ->label('Penerima Gudang')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->label('Dibuat Pada')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status_penerimaan')
                    ->label('Status Penerimaan')
                    ->options([
                        'Lengkap' => 'Lengkap (Sesuai PO)',
                        'Kurang' => 'Kurang / Sebagian',
                        'Rusak' => 'Ada Rusak / Cacat',
                    ]),

                SelectFilter::make('status_verifikasi_finance')
                    ->label('Verifikasi Finance')
                    ->options([
                        'Menunggu Pemeriksaan' => 'Menunggu Pemeriksaan',
                        'Disetujui' => 'Disetujui',
                        'Ditolak' => 'Ditolak',
                    ]),

                SelectFilter::make('arsip_status')
                    ->label('Arsip SCM')
                    ->options(self::ARSIP_STATUS_LABELS)
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->whereArsipStatus($data['value']) : $query),

                SelectFilter::make('nama_gudang')
                    ->label('Gudang / Depo')
                    ->options(fn () => PurchaseOrderResource::getEloquentQuery()->whereNotNull('nama_gudang')->where('nama_gudang', '!=', '')->distinct()->pluck('nama_gudang', 'nama_gudang')->toArray()),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                ArsipPurchaseOrderActions::choose(),
                ArsipPurchaseOrderActions::resend(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->modalDescription(fn (Collection $records): ?string => ArsipPurchaseOrderActions::deleteWarning($records)),
                ]),
            ]);
    }
}
