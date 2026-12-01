<?php

namespace App\Filament\Resources\FreightInvoices\Schemas;

use App\Models\ExpeditionRateCard;
use App\Models\FreightInvoice;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

class FreightInvoiceForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                Select::make('expedition_id')
                    ->label('Ekspedisi')
                    ->relationship('expedition', 'name')
                    ->preload()
                    ->searchable()
                    ->required()
                    ->live()
                    ->afterStateUpdated(fn (?string $state, Set $set) => $set('origin_city', static::defaultOrigins($state))),

                Select::make('origin_city')
                    ->label('Kota Asal Pengiriman')
                    ->options(fn (Get $get): array => static::origins($get('expedition_id')))
                    ->multiple()
                    ->searchable()
                    ->required()
                    ->disabled(fn (Get $get): bool => blank($get('expedition_id')))
                    ->placeholder(fn (Get $get): string => blank($get('expedition_id')) ? 'Pilih ekspedisi terlebih dahulu' : 'Pilih satu atau beberapa kota asal')
                    ->formatStateUsing(fn (mixed $state): array => FreightInvoice::decodeOriginCities($state))
                    ->dehydrateStateUsing(fn (mixed $state): ?string => FreightInvoice::encodeOriginCities($state))
                    ->helperText('Bisa pilih satu atau beberapa kota asal untuk mencocokkan Tarif Kontrak bila dalam satu file ada beberapa rute asal pengiriman.'),

                TextInput::make('invoice_number')
                    ->label('Nomor Invoice')
                    ->placeholder('Opsional, kosongkan = pakai nama file')
                    ->required(fn (string $operation): bool => $operation === 'edit')
                    ->unique(ignoreRecord: true),

                // Upload hanya saat membuat; file asli dari ekspedisi dibaca apa adanya
                FileUpload::make('invoice_file')
                    ->label('File Invoice dari Ekspedisi (.xlsx / .csv)')
                    ->disk('local')
                    ->directory('freight_invoices')
                    ->acceptedFileTypes([
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        'text/csv',
                        'text/plain',
                        'application/octet-stream',
                    ])
                    ->storeFileNamesIn('invoice_file_name')
                    ->required()
                    ->maxSize(51200)
                    ->helperText('Upload file apa adanya. Tarif & berat setiap resi dicek ke Tarif Kontrak.')
                    ->visibleOn('create')
                    ->columnSpanFull(),

                DatePicker::make('invoice_date')
                    ->label('Tanggal Invoice')
                    ->required()
                    ->visibleOn('edit'),

                Textarea::make('notes')
                    ->label('Catatan')
                    ->visibleOn('edit')
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Kebanyakan kiriman dari Jakarta; kalau ekspedisi hanya punya satu kota asal, langsung dipilih.
     */
    public static function defaultOrigin(mixed $expeditionId): ?string
    {
        $origins = static::origins($expeditionId);

        return count($origins) === 1 ? (string) array_key_first($origins) : (isset($origins['JAKARTA']) ? 'JAKARTA' : null);
    }

    /**
     * Nilai awal multi-select kota asal saat memilih ekspedisi.
     *
     * @return list<string>
     */
    public static function defaultOrigins(mixed $expeditionId): array
    {
        $default = static::defaultOrigin($expeditionId);

        return $default !== null ? [$default] : [];
    }

    /**
     * Kota asal yang tersedia di Tarif Kontrak ekspedisi (di-cache mengikuti versi route cache rate card
     * agar dropdown tetap instan meski ekspedisi punya ratusan ribu tarif seperti J&T Cargo).
     *
     * @return array<string, string>
     */
    public static function origins(mixed $expeditionId): array
    {
        if (blank($expeditionId)) {
            return [];
        }

        return ExpeditionRateCard::activeOriginsForExpedition((int) $expeditionId);
    }
}
