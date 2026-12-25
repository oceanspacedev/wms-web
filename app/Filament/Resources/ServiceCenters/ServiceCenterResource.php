<?php

namespace App\Filament\Resources\ServiceCenters;

use App\Filament\Resources\ServiceCenters\Pages\ManageServiceCenters;
use App\Models\ServiceCenter;
use App\Support\WhatsAppNumber;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class ServiceCenterResource extends Resource
{
    protected static ?string $model = ServiceCenter::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWrenchScrewdriver;

    protected static UnitEnum|string|null $navigationGroup = 'Master Data';

    protected static ?string $slug = 'master-service-center';

    protected static ?string $navigationLabel = 'Master Service Center';

    protected static ?string $modelLabel = 'Service Center';

    protected static ?string $pluralModelLabel = 'Master Service Center';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            TextInput::make('name')->label('Nama Service Center')->required()->maxLength(120)
                ->placeholder('Nama dan cabang Service Center'),
            Textarea::make('address')->label('Alamat lengkap')->required()->rows(3)->maxLength(500)
                ->placeholder('Jalan, nomor, kecamatan, kota, dan kode pos'),
            TextInput::make('whatsapp')->label('Nomor WhatsApp')->tel()->required()
                ->placeholder('081234567890')
                ->regex('/^(?:\+62|62|0)[1-9][0-9]{7,12}$/')
                ->validationMessages(['regex' => 'Masukkan nomor WhatsApp Indonesia tanpa spasi, diawali 0, 62, atau +62.'])
                ->dehydrateStateUsing(fn (string $state): string => WhatsAppNumber::normalize($state)),
            Toggle::make('is_active')->label('Aktif')->default(true)
                ->helperText('Hanya Service Center aktif yang bisa dipilih saat verifikasi retur.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('name')
            ->emptyStateHeading('Belum ada Service Center')
            ->emptyStateDescription('Tambahkan tujuan servis agar admin bisa mengarahkan dealer saat verifikasi retur.')
            ->columns([
                TextColumn::make('name')->label('Service Center')->searchable()->sortable()->wrap(),
                TextColumn::make('address')->label('Alamat')->searchable()->wrap(),
                TextColumn::make('whatsapp')->label('WhatsApp')->searchable()->prefix('+'),
                TextColumn::make('is_active')->label('Status')->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Aktif' : 'Nonaktif')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
            ])
            ->recordActions([
                EditAction::make()->label('Ubah')->modalHeading('Ubah Service Center')
                    ->modalDescription('Perubahan tidak memengaruhi arahan yang sudah diberikan kepada dealer.')
                    ->modalSubmitActionLabel('Simpan perubahan')->successNotificationTitle('Service Center diperbarui'),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageServiceCenters::route('/')];
    }
}
