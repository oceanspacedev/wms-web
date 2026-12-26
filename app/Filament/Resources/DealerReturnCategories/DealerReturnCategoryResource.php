<?php

namespace App\Filament\Resources\DealerReturnCategories;

use App\Filament\Resources\DealerReturnCategories\Pages\ManageDealerReturnCategories;
use App\Models\DealerReturn;
use App\Models\DealerReturnCategory;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use UnitEnum;

class DealerReturnCategoryResource extends Resource
{
    protected static ?string $model = DealerReturnCategory::class;

    protected static bool $shouldRegisterNavigation = false;

    protected static bool $isGloballySearchable = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static UnitEnum|string|null $navigationGroup = 'Master Data';

    protected static ?string $slug = 'master-retur';

    protected static ?string $modelLabel = 'Master Retur';

    protected static ?string $pluralModelLabel = 'Master Retur';

    protected static ?string $recordTitleAttribute = 'code';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components(self::categoryFields(true));
    }

    public static function categoryFields(bool $editing = false): array
    {
        return [
            Section::make('Informasi kategori')->columns(['sm' => 3])->schema([
                TextInput::make('code')->label('Kode')->required()->maxLength(24)
                    ->disabled($editing)->placeholder('Contoh: GARANSI')
                    ->regex('/^[a-zA-Z][a-zA-Z0-9_-]*$/')
                    ->mutateStateForValidationUsing(fn (?string $state): string => strtoupper($state ?? ''))
                    ->dehydrateStateUsing(fn (?string $state): string => strtoupper($state ?? ''))
                    ->unique(table: DealerReturnCategory::class, ignoreRecord: $editing)
                    ->validationMessages(['unique' => 'Kode sudah digunakan.', 'regex' => 'Awali dengan huruf. Gunakan huruf, angka, tanda hubung, atau garis bawah.']),
                TextInput::make('name')->label('Nama')->required()->maxLength(100)->columnSpan(['sm' => 2]),
                Textarea::make('description')->label('Penjelasan untuk dealer')->maxLength(500)->rows(2)->columnSpanFull(),
                Toggle::make('is_active')->label('Aktif di formulir dealer')->default(true)->columnSpanFull(),
                Toggle::make('allows_service')->label('Izinkan arahan ke Service Center')->default(false)->columnSpanFull()
                    ->helperText('Berlaku saat verifikasi, termasuk pengajuan yang masih menunggu keputusan. Setiap subkategori punya pengaturan sendiri.'),
            ]),
            Section::make('Pembelian dan unit')
                ->description('Kontak dealer selalu wajib. Batas pembelian '.DealerReturn::MAX_DAYS.' hari berlaku jika tanggal diisi, kecuali untuk Retur Fresh. Tanpa IMEI, pengajuan ganda tidak bisa dideteksi.')
                ->columns(['sm' => 2, 'lg' => 3])
                ->schema(self::modeInputs(DealerReturnCategory::UNIT_FIELDS)),
            Section::make('Foto dan video bukti')
                ->columns(['sm' => 2, 'lg' => 3])
                ->schema(self::modeInputs(DealerReturn::PHOTOS + DealerReturn::VIDEOS)),
            Repeater::make('extras')->label('Kolom tambahan')
                ->helperText('Tambahkan hingga 10 kolom per kategori. Gunakan nama yang berbeda untuk setiap kolom.')
                ->schema([
                    TextInput::make('label')->label('Nama kolom')->required()->distinct()->maxLength(80)
                        ->rule(Rule::notIn(array_values(DealerReturnCategory::UNIT_FIELDS + DealerReturn::PHOTOS + DealerReturn::VIDEOS))),
                    Select::make('type')->label('Jenis')->options(DealerReturnCategory::TYPES)->default('text')->required(),
                    Select::make('mode')->label('Pengisian')->options(DealerReturnCategory::MODES)->default('required')->required(),
                ])
                ->columns(['sm' => 3])->defaultItems(0)->maxItems(10)
                ->addActionLabel('Tambah kolom'),
        ];
    }

    /**
     * @param  array<string, string>  $fields
     * @return list<Select>
     */
    private static function modeInputs(array $fields): array
    {
        $inputs = [];
        $defaults = DealerReturnCategory::defaultModes('');
        foreach ($fields as $key => $label) {
            $inputs[] = Select::make('modes.'.$key)->label($label)->options(DealerReturnCategory::MODES)->default($defaults[$key])->required();
        }

        return $inputs;
    }

    public static function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn (Builder $query): Builder => $query->with('parent')->withCount('activeChildren'))
            ->defaultSort(fn (Builder $query): Builder => $query->orderByRaw('COALESCE(parent_id, id)')->orderBy('id'))
            ->columns([
                TextColumn::make('code')->label('Kategori')->searchable(['code', 'name'])->wrap()
                    ->formatStateUsing(fn (DealerReturnCategory $record): string => $record->label())
                    ->description(fn (DealerReturnCategory $record): ?string => $record->parent
                        ? 'Subkategori '.$record->parent->code
                        : ($record->active_children_count ? $record->active_children_count.' subkategori aktif' : null)),
                TextColumn::make('is_active')->label('Status')->badge()
                    ->state(fn (DealerReturnCategory $record): string => $record->is_active && ($record->parent?->is_active ?? true) ? 'Aktif' : 'Nonaktif')
                    ->color(fn (string $state): string => $state === 'Aktif' ? 'success' : 'gray'),
                TextColumn::make('required')->label('Kolom wajib')
                    ->state(fn (DealerReturnCategory $record): int|string => $record->active_children_count ? '—' : collect($record->formFields())->where('mode', 'required')->count()),
                TextColumn::make('optional')->label('Kolom opsional')
                    ->state(fn (DealerReturnCategory $record): int|string => $record->active_children_count ? '—' : collect($record->formFields())->where('mode', 'optional')->count()),
                TextColumn::make('proofs')->label('Bukti wajib')->wrap()->placeholder('Tidak ada')
                    ->state(fn (DealerReturnCategory $record): string => $record->active_children_count ? 'Sesuai subkategori' : collect($record->formFields())
                        ->where('mode', 'required')->whereIn('type', ['photo', 'video'])->implode('label', ', ')),
            ])
            ->recordActions([
                Action::make('addSubcategory')->label('Tambah subkategori')->icon(Heroicon::OutlinedPlus)
                    ->visible(fn (DealerReturnCategory $record): bool => ! $record->parent_id && static::canCreate())
                    ->modalHeading(fn (DealerReturnCategory $record): string => 'Tambah subkategori untuk '.$record->code)
                    ->modalDescription('Kolom awal disalin dari kategori induk dan bisa diubah di sini. Dealer wajib memilih subkategori jika ada yang aktif.')
                    ->modalWidth(Width::FourExtraLarge)->stickyModalFooter()
                    ->schema(self::categoryFields())
                    ->fillForm(fn (DealerReturnCategory $record): array => $record->only('modes', 'extras', 'allows_service') + ['is_active' => true])
                    ->modalSubmitActionLabel('Simpan subkategori')
                    ->action(function (DealerReturnCategory $record, array $data): void {
                        Gate::authorize('create', DealerReturnCategory::class);
                        abort_if($record->parent_id, 403);
                        DealerReturnCategory::create(['parent_id' => $record->id] + $data);
                    })
                    ->successNotificationTitle('Subkategori ditambahkan'),
                EditAction::make()->label('Atur kolom dan servis')
                    ->modalHeading(fn (DealerReturnCategory $record): string => 'Pengaturan retur '.$record->code)
                    ->modalDescription(fn (DealerReturnCategory $record): string => $record->active_children_count
                        ? 'Dealer mengikuti syarat subkategori aktif. Pengaturan kolom ini akan disalin saat menambah subkategori baru.'
                        : 'Pengaturan kolom berlaku untuk pengajuan baru. Kolom yang disembunyikan tidak akan diminta dari dealer.')
                    ->modalWidth(Width::FourExtraLarge)->stickyModalFooter()
                    ->modalSubmitActionLabel('Simpan pengaturan')
                    ->successNotificationTitle('Pengaturan retur disimpan'),
                DeleteAction::make()->label('Hapus')
                    ->modalHeading(fn (DealerReturnCategory $record): string => 'Hapus '.$record->code.'?')
                    ->modalDescription(fn (DealerReturnCategory $record): string => 'Kategori '.$record->label().' akan dihapus permanen dari Master Retur.')
                    ->modalSubmitActionLabel('Hapus')
                    ->before(function (DeleteAction $action, DealerReturnCategory $record): void {
                        $childrenCount = $record->children()->count();
                        if ($childrenCount > 0) {
                            Notification::make()
                                ->title('Kategori tidak bisa dihapus')
                                ->body("Masih ada {$childrenCount} subkategori di bawah {$record->code}. Hapus subkategorinya terlebih dahulu atau nonaktifkan kategori ini.")
                                ->danger()
                                ->send();

                            $action->cancel();

                            return;
                        }

                        $returnsCount = $record->dealerReturnsCount();
                        if ($returnsCount > 0) {
                            Notification::make()
                                ->title('Kategori tidak bisa dihapus')
                                ->body("Kategori {$record->code} sudah dipakai oleh {$returnsCount} pengajuan retur. Nonaktifkan saja agar riwayat retur tetap rapi.")
                                ->danger()
                                ->send();

                            $action->cancel();
                        }
                    })
                    ->successNotificationTitle('Kategori dihapus'),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageDealerReturnCategories::route('/')];
    }
}
