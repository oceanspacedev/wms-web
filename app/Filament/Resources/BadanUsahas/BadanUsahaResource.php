<?php

namespace App\Filament\Resources\BadanUsahas;

use App\Filament\Resources\BadanUsahas\Pages\ManageBadanUsahas;
use App\Models\BadanUsaha;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Master badan usaha penerbit surat jalan. Alias = potongan ejaan yang menandai badan usaha ini
 * di laporan CSA, spreadsheet lama, dan hasil baca foto nota ("MEDIA SELUL" untuk SELULAR/SELULLER/SELULER).
 */
class BadanUsahaResource extends Resource
{
    protected static ?string $model = BadanUsaha::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static \UnitEnum|string|null $navigationGroup = 'Master Data';

    protected static ?string $navigationLabel = 'Master Badan Usaha';

    protected static ?string $modelLabel = 'Badan Usaha';

    protected static ?string $pluralModelLabel = 'Badan Usaha';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                TextInput::make('kode')
                    ->label('Kode')
                    ->placeholder('Contoh: MSI')
                    ->required()
                    ->maxLength(20)
                    ->unique(ignoreRecord: true),

                TextInput::make('nama')
                    ->label('Nama Resmi')
                    ->placeholder('Contoh: PT. MEDIA SELULAR INDONESIA')
                    ->required()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true),

                TagsInput::make('aliases')
                    ->label('Alias / Potongan Ejaan')
                    ->placeholder('Contoh: MEDIA SELUL')
                    ->helperText('Teks badan usaha yang mengandung salah satu alias ini dianggap badan usaha ini. Minimal 5 huruf; titik dan koma diabaikan.')
                    ->splitKeys([',']),

                Toggle::make('is_active')
                    ->label('Aktif (bisa dipilih di aplikasi)')
                    ->default(true),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withCount('trackingOrders'))
            ->defaultSort('nama')
            ->paginated(false)
            ->columns([
                TextColumn::make('kode')
                    ->label('Kode')
                    ->weight('bold')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('nama')
                    ->label('Nama Resmi')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('aliases')
                    ->label('Alias')
                    ->badge()
                    ->color('gray')
                    ->placeholder('-'),

                TextColumn::make('tracking_orders_count')
                    ->label('Surat Jalan')
                    ->numeric(locale: 'id')
                    ->sortable(),

                IconColumn::make('is_active')
                    ->label('Aktif')
                    ->boolean(),
            ])
            ->recordActions([
                EditAction::make()
                    ->modalWidth(Width::Large),
                // Badan usaha yang sudah dipakai surat jalan cukup dinonaktifkan
                DeleteAction::make()
                    ->hidden(fn (BadanUsaha $record): bool => $record->tracking_orders_count > 0),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageBadanUsahas::route('/'),
        ];
    }
}
