<?php

namespace App\Filament\Resources\TrackingOrders\Schemas;

use App\Models\BadanUsaha;
use App\Models\Depo;
use App\Models\TrackingOrder;
use App\Models\TrackingOrderRevision;
use App\Support\MediaFileName;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class TrackingOrderForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Informasi Surat Jalan & Dealer')
                    ->description('Detail identitas dealer dan nomor surat jalan')
                    ->extraAttributes(['class' => 'h-full'])
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                self::withRepairHint(TextInput::make('nama_dealer'))
                                    ->label('Nama Dealer')
                                    ->maxLength(255)
                                    ->placeholder('Contoh: PT BCA / Mega Lestari Jaya'),

                                self::withRepairHint(TextInput::make('no_sj'))
                                    ->label('Nomer Surat Jalan')
                                    ->required()
                                    ->maxLength(100)
                                    ->placeholder('Contoh: 2401304519'),
                            ]),

                        // No SJ hanya unik per badan usaha; kosongkan untuk ditebak dari data pengiriman
                        self::withRepairHint(Select::make('badan_usaha_id'))
                            ->label('Badan Usaha')
                            ->placeholder('Otomatis dari data pengiriman')
                            ->relationship('badanUsaha', 'nama', fn (Builder $query, ?TrackingOrder $record): Builder => $query->where(fn (Builder $q) => $q->where('is_active', true)->orWhere('id', $record?->badan_usaha_id)))
                            // Diganti di form: asalnya jadi isian admin, termasuk menggantikan hasil tebakan
                            ->saveRelationshipsUsing(function (TrackingOrder $record, mixed $state): void {
                                $badanUsahaId = filled($state) ? (int) $state : null;

                                if ($badanUsahaId !== $record->badan_usaha_id) {
                                    $record->fill(['badan_usaha_id' => $badanUsahaId, 'badan_usaha_source' => $badanUsahaId !== null ? BadanUsaha::SOURCE_ADMIN : null])->save();
                                }
                            })
                            ->searchable(['nama', 'kode'])
                            ->preload()
                            ->columnSpanFull(),

                        self::withRepairHint(Textarea::make('alamat_dealer'))
                            ->label('Alamat Dealer')
                            ->rows(3)
                            ->columnSpanFull()
                            ->placeholder('Alamat lengkap dealer tujuan'),

                        Grid::make(2)
                            ->schema([
                                self::withRepairHint(DatePicker::make('tanggal_nota'))
                                    ->label('Tanggal Nota')
                                    ->native(false),

                                DatePicker::make('tanggal_pengiriman')
                                    ->label('Tanggal Pengiriman')
                                    ->native(false),
                            ]),

                        self::withRepairHint(TextInput::make('jumlah_value_nota'))
                            ->label('Jumlah Value Nota')
                            ->numeric()
                            ->prefix('Rp')
                            ->default(0)
                            ->columnSpanFull(),
                    ]),

                Section::make('Bukti Pengiriman & Penerimaan')
                    ->description('Dokumentasi serah terima barang, foto fisik, dan alamat')
                    ->extraAttributes(['class' => 'h-full'])
                    ->schema([
                        Grid::make(3)
                            ->schema([
                                TextInput::make('nama_pengirim')
                                    ->label('Nama Pengirim')
                                    ->maxLength(255)
                                    ->placeholder('Contoh: Heidy / Tomy / Fauzan'),

                                // Kosongkan: otomatis dari depo akun kurir yang mencatat SJ
                                Select::make('depo_id')
                                    ->label('Depo')
                                    ->placeholder('Otomatis dari akun kurir')
                                    ->relationship('depo', 'nama')
                                    ->getOptionLabelFromRecordUsing(fn (Depo $record): string => $record->label())
                                    ->searchable(['nama', 'kode'])
                                    ->preload(),

                                TextInput::make('nama_penerima')
                                    ->label('Nama Penerima')
                                    ->maxLength(255)
                                    ->placeholder('Contoh: Imas / Rini / Syifa'),
                            ]),

                        Textarea::make('address')
                            ->label('Address / Alamat Serah Terima')
                            ->rows(3)
                            ->columnSpanFull()
                            ->placeholder('Contoh: Jalan Ibu Inggit Garnasih, Ciateul, Bandung City, West Java, Indonesia'),

                        Grid::make(2)
                            ->schema([
                                TextInput::make('latitude')
                                    ->label('Latitude')
                                    ->numeric()
                                    ->placeholder('Contoh: -6.917464'),

                                TextInput::make('longitude')
                                    ->label('Longitude')
                                    ->numeric()
                                    ->placeholder('Contoh: 107.619123'),
                            ]),

                        Grid::make(2)
                            ->schema([
                                FileUpload::make('foto_nota_sj')
                                    ->label('Foto Nota Surat Jalan')
                                    ->image()
                                    ->directory('tracking-orders/nota')
                                    ->getUploadedFileNameForStorageUsing(fn (TemporaryUploadedFile $file, Get $get): string => MediaFileName::make($file, $get('no_sj'), 'nota'))
                                    ->openable()
                                    ->downloadable(),

                                FileUpload::make('foto_penerima')
                                    ->label('Foto Penerima')
                                    ->image()
                                    ->directory('tracking-orders/penerima')
                                    ->getUploadedFileNameForStorageUsing(fn (TemporaryUploadedFile $file, Get $get): string => MediaFileName::make($file, $get('no_sj'), 'penerima'))
                                    ->openable()
                                    ->downloadable(),
                            ]),

                        Textarea::make('notes')
                            ->label('Catatan Kurir')
                            ->rows(2)
                            ->maxLength(1000)
                            ->columnSpanFull()
                            ->placeholder('Contoh: 4 koli, diterima lengkap'),
                    ]),
            ]);
    }

    /**
     * Pasang ikon ✨ + tooltip "Sebelumnya: ..." pada kolom yang pernah diperbaiki dari foto nota.
     *
     * @template TField of Field
     *
     * @param  TField  $field
     * @return TField
     */
    private static function withRepairHint(Field $field): Field
    {
        $name = $field->getName();

        return $field
            ->hintIcon(
                fn (?TrackingOrder $record): ?Heroicon => self::previousValue($record, $name) !== null ? Heroicon::Sparkles : null,
                tooltip: fn (?TrackingOrder $record): ?string => self::previousValue($record, $name),
            )
            ->hintColor('success');
    }

    /**
     * Nilai sebelum diperbaiki dari foto nota untuk tooltip ✨ di kolom, dari perbaikan terakhir yang masih berlaku.
     */
    private static function previousValue(?TrackingOrder $record, string $field): ?string
    {
        if ($record === null || $record->nota_verified_at === null) {
            return null;
        }

        static $memo = [];
        $key = $record->getKey().'@'.$record->updated_at?->timestamp;

        $memo[$key] ??= $record->revisions()
            ->whereIn('source', TrackingOrderRevision::REPAIR_SOURCES)
            ->where('status', '!=', TrackingOrderRevision::STATUS_REVERTED)
            ->get()
            ->flatMap(fn (TrackingOrderRevision $revision): array => $revision->appliedChanges())
            ->reverse()
            ->keyBy('field')
            ->map(fn (array $change): string => 'Sebelumnya: '.($change['old_display'] ?? '-'))
            ->all();

        return $memo[$key][$field] ?? null;
    }
}
