<?php

namespace App\Filament\Resources\DealerAliases;

use App\Filament\Resources\DealerAliases\Pages\ManageDealerAliases;
use App\Models\DealerAlias;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Validation\Rules\Unique;

/**
 * Master alias dealer: nama dealer di nota kurir yang menunjuk dealer laporan walau namanya lain (nama PT vs nama
 * toko, nama pemilik). Dipakai pencocokan Surat Jalan ↔ Data Pengiriman sebagai pengganti syarat nama dealer saja.
 */
class DealerAliasResource extends Resource
{
    protected static ?string $model = DealerAlias::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static \UnitEnum|string|null $navigationGroup = 'Master Data';

    protected static ?string $navigationLabel = 'Alias Dealer';

    protected static ?string $modelLabel = 'Alias Dealer';

    protected static ?string $pluralModelLabel = 'Alias Dealer';

    protected static ?int $navigationSort = 2;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                TextInput::make('courier_dealer')
                    ->label('Nama di nota kurir')
                    ->placeholder('Contoh: CV MITRA MANDIRI SUKSES')
                    ->helperText('Ejaan kurir yang sedikit beda tetap dikenali.')
                    ->required()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule, Get $get): Unique => $rule
                        ->where('report_dealer', DealerAlias::normalize($get('report_dealer'))))
                    ->dehydrateStateUsing(fn (?string $state): string => DealerAlias::normalize($state)),

                TextInput::make('report_dealer')
                    ->label('Nama di laporan (Data Pengiriman)')
                    ->placeholder('Contoh: SMART CELL')
                    ->helperText('Persis seperti kolom Tujuan Dealer di Data Pengiriman.')
                    ->required()
                    ->maxLength(255)
                    ->dehydrateStateUsing(fn (?string $state): string => DealerAlias::normalize($state)),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('creator:id,name'))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('courier_dealer')
                    ->label('Nama di nota kurir')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('report_dealer')
                    ->label('Nama di laporan')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('source')
                    ->label('Asal')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => DealerAlias::SOURCE_LABELS[$state] ?? $state)
                    ->color('gray'),

                TextColumn::make('creator.name')
                    ->label('Oleh')
                    ->placeholder('-'),

                TextColumn::make('created_at')
                    ->label('Dibuat')
                    ->dateTime('d M Y H:i')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('source')
                    ->label('Asal')
                    ->options(DealerAlias::SOURCE_LABELS),
            ])
            ->recordActions([
                EditAction::make()
                    ->modalWidth(Width::Large),
                DeleteAction::make()
                    ->modalDescription('Surat jalan yang tertaut otomatis karena alias ini dinilai ulang dan bisa terlepas.'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageDealerAliases::route('/'),
        ];
    }
}
