<?php

namespace App\Filament\Resources\TrackingOrders\Tables;

use App\Filament\Resources\Corrections\Actions\CorrectionDeleteActions;
use App\Filament\Resources\TrackingOrders\Actions\DataPengirimanAction;
use App\Filament\Resources\TrackingOrders\Actions\MatchResolutionActions;
use App\Filament\Resources\TrackingOrders\Actions\VerifyNotaAction;
use App\Filament\Resources\TrackingOrders\TrackingOrderResource;
use App\Models\BadanUsaha;
use App\Models\TrackingOrder;
use App\Models\TrackingOrderRevision;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class TrackingOrdersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            // Status pasangan dengan Data Pengiriman dihitung langsung dari data, tidak disimpan
            ->modifyQueryUsing(fn (Builder $query): Builder => DataPengirimanAction::modifyTableQuery($query))
            ->columns([
                TextColumn::make('nama_dealer')
                    ->label('Nama Dealer')
                    ->searchable()
                    ->sortable()
                    ->limit(25)
                    ->tooltip(fn ($record) => $record->nama_dealer),

                TextColumn::make('no_sj')
                    ->label('Nomer Surat Jalan')
                    ->searchable()
                    ->sortable()
                    ->copyable()
                    ->weight('bold'),

                TextColumn::make('no_sj_input')
                    ->label('No SJ Ketikan Kurir')
                    ->placeholder('-')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('match_status')
                    ->label('Data Pengiriman')
                    ->badge()
                    ->formatStateUsing(fn (TrackingOrder $record): string => DataPengirimanAction::tableIndicator($record)['label'])
                    ->color(fn (TrackingOrder $record): string => DataPengirimanAction::tableIndicator($record)['color'])
                    ->description(fn (TrackingOrder $record): ?string => DataPengirimanAction::tableIndicator($record)['short'] ?? null)
                    ->tooltip(fn (TrackingOrder $record): string => DataPengirimanAction::tableIndicator($record)['text']),

                TextColumn::make('alamat_dealer')
                    ->label('Alamat Dealer')
                    ->limit(30)
                    ->tooltip(fn ($record) => $record->alamat_dealer)
                    ->searchable(),

                TextColumn::make('jumlah_value_nota')
                    ->label('Jumlah Value Nota')
                    ->numeric(decimalPlaces: 0)
                    ->sortable(),

                TextColumn::make('tanggal_nota')
                    ->label('Tanggal Nota')
                    ->date('d/m/Y')
                    ->sortable(),

                TextColumn::make('tanggal_pengiriman')
                    ->label('Tanggal Pengiriman')
                    ->date('d/m/Y')
                    ->sortable(),

                TextColumn::make('nama_pengirim')
                    ->label('Nama Pengirim')
                    ->badge()
                    ->color('info')
                    ->searchable()
                    ->placeholder('-'),

                TextColumn::make('badanUsaha.kode')
                    ->label('Badan Usaha')
                    ->badge()
                    ->color(fn (TrackingOrder $record): string => $record->badan_usaha_source === BadanUsaha::SOURCE_CSA_MATCH ? 'gray' : 'primary')
                    ->tooltip(fn (TrackingOrder $record): ?string => $record->badanUsaha
                        ? $record->badanUsaha->nama.' ('.(BadanUsaha::SOURCE_LABELS[$record->badan_usaha_source] ?? '-').')'
                        : null)
                    ->placeholder('Belum diketahui')
                    ->sortable(),

                TextColumn::make('nota_verification_status')
                    ->label('Verifikasi Nota')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => TrackingOrderRevision::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state): string => TrackingOrderRevision::STATUS_COLORS[$state] ?? 'gray')
                    ->tooltip(fn (TrackingOrder $record): ?string => $record->nota_verified_at?->translatedFormat('d M Y H:i'))
                    ->placeholder('Belum')
                    ->sortable(),

                // Otomatis dari depo akun kurir saat SJ dicatat
                TextColumn::make('depo.nama')
                    ->label('Depo')
                    ->placeholder('-')
                    ->sortable(),

                TextColumn::make('nama_penerima')
                    ->label('Nama Penerima')
                    ->searchable()
                    ->placeholder('-'),

                ImageColumn::make('foto_nota_sj')
                    ->label('Foto Nota Surat Jalan')
                    ->circular()
                    ->checkFileExistence(false),

                ImageColumn::make('foto_penerima')
                    ->label('Foto Penerima')
                    ->circular()
                    ->checkFileExistence(false),

                TextColumn::make('address')
                    ->label('Address')
                    ->limit(30)
                    ->tooltip(fn ($record) => $record->address)
                    ->searchable(),

                TextColumn::make('latitude')
                    ->label('Lat')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('longitude')
                    ->label('Long')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('tanggal_pengiriman', 'desc')
            ->filters([
                SelectFilter::make('nama_pengirim')
                    ->label('Filter Driver / Pengirim')
                    ->options(fn () => TrackingOrderResource::getEloquentQuery()->whereNotNull('nama_pengirim')->where('nama_pengirim', '!=', '')->distinct()->pluck('nama_pengirim', 'nama_pengirim')->toArray()),

                SelectFilter::make('badan_usaha_id')
                    ->label('Badan Usaha')
                    ->relationship('badanUsaha', 'nama')
                    ->searchable()
                    ->preload(),

                Filter::make('tanpa_badan_usaha')
                    ->label('Badan usaha belum diketahui')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereNull('badan_usaha_id')),

                SelectFilter::make('nota_verification_status')
                    ->label('Hasil Verifikasi Nota')
                    ->options(['belum' => 'Belum diverifikasi', ...TrackingOrderRevision::STATUS_LABELS])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        null, '' => $query,
                        'belum' => $query->whereNull('nota_verification_status'),
                        default => $query->where('nota_verification_status', $data['value']),
                    }),

                SelectFilter::make('depo')
                    ->label('Depo')
                    ->relationship('depo', 'nama')
                    ->searchable()
                    ->preload(),

                // Untuk export per periode
                Filter::make('periode')
                    ->label('Periode Tanggal Pengiriman')
                    ->schema([
                        DatePicker::make('dari')->label('Tanggal pengiriman dari'),
                        DatePicker::make('sampai')->label('Sampai'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['dari'] ?? null, fn (Builder $q, $date): Builder => $q->whereDate('tanggal_pengiriman', '>=', $date))
                        ->when($data['sampai'] ?? null, fn (Builder $q, $date): Builder => $q->whereDate('tanggal_pengiriman', '<=', $date)))
                    ->indicateUsing(function (array $data): ?string {
                        if (blank($data['dari'] ?? null) && blank($data['sampai'] ?? null)) {
                            return null;
                        }

                        return 'Pengiriman: '.($data['dari'] ?? '…').' s/d '.($data['sampai'] ?? '…');
                    }),
            ])
            ->recordActions([
                DataPengirimanAction::make()->iconButton()->tooltip('Data Pengiriman'),
                ViewAction::make(),
                EditAction::make(),
                MatchResolutionActions::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    VerifyNotaAction::makeBulk(),
                    CorrectionDeleteActions::bulk(),
                ]),
            ]);
    }
}
