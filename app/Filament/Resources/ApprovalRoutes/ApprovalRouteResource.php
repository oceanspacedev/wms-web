<?php

namespace App\Filament\Resources\ApprovalRoutes;

use App\Filament\Resources\ApprovalRoutes\Pages\ManageApprovalRoutes;
use App\Models\ApprovalRoute;
use App\Models\Depo;
use App\Models\User;
use App\Services\Corrections\CorrectionApprovers;
use App\Support\ApprovalStep;
use BackedEnum;
use Closure;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\ToggleButtons;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Jalur Persetujuan: super admin menentukan siapa yang menyetujui perbaikan SJ dan PO, per depo dan per jenis
 * data. Jalur paling khusus yang dipakai; jalur bawaan (semua depo, SJ dan PO) tidak bisa dihapus.
 */
class ApprovalRouteResource extends Resource
{
    protected static ?string $model = ApprovalRoute::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static \UnitEnum|string|null $navigationGroup = 'Pengaturan';

    protected static ?string $navigationLabel = 'Jalur Persetujuan';

    protected static ?string $modelLabel = 'Jalur Persetujuan';

    protected static ?string $pluralModelLabel = 'Jalur Persetujuan';

    protected static ?string $slug = 'jalur-persetujuan';

    protected static ?int $navigationSort = 2;

    public static function canViewAny(): bool
    {
        return self::isSuperAdmin();
    }

    public static function canCreate(): bool
    {
        return self::isSuperAdmin();
    }

    public static function canEdit(Model $record): bool
    {
        return self::isSuperAdmin();
    }

    public static function canDelete(Model $record): bool
    {
        return self::isSuperAdmin() && $record instanceof ApprovalRoute && ! $record->isDefault();
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                Select::make('depo_id')
                    ->label('Berlaku untuk depo')
                    ->placeholder('Semua depo')
                    ->options(fn (): array => Depo::query()->orderBy('nama')->get()->mapWithKeys(fn (Depo $depo): array => [$depo->id => $depo->label()])->all())
                    ->searchable()
                    ->disabled(fn (?ApprovalRoute $record): bool => (bool) $record?->isDefault())
                    ->helperText('Depo akun yang mencatat data.')
                    ->rules([fn (Get $get, ?ApprovalRoute $record): Closure => self::uniqueScopeRule($get, $record)]),

                Select::make('kind')
                    ->label('Berlaku untuk data')
                    ->placeholder('SJ dan PO')
                    ->options(['tracking_order' => 'Surat Jalan (SJ)', 'purchase_order' => 'Penerimaan PO'])
                    ->disabled(fn (?ApprovalRoute $record): bool => (bool) $record?->isDefault()),

                Repeater::make('steps')
                    ->label('Urutan persetujuan')
                    ->helperText('Disetujui berurutan dari atas ke bawah; satu orang di tiap langkah cukup. Pengaju tidak pernah menyetujui perbaikannya sendiri: langkah yang tidak punya penyetuju lain dilewati, dan bila tidak ada yang tersisa, super admin yang menyetujui. Kosongkan bila perbaikan langsung tersimpan tanpa persetujuan.')
                    ->schema([
                        ToggleButtons::make('type')
                            ->label('Disetujui oleh')
                            ->options(ApprovalStep::TYPE_LABELS)
                            ->default(ApprovalStep::DEPO_ADMIN)
                            ->inline()
                            ->required()
                            ->live(),

                        Select::make('user_ids')
                            ->label('Akun')
                            ->helperText('Satu dari akun ini cukup untuk menyetujui langkah ini.')
                            ->multiple()
                            ->searchable()
                            ->options(fn (): array => User::query()->orderBy('name')->pluck('name', 'id')->all())
                            ->visible(fn (Get $get): bool => $get('type') === ApprovalStep::USERS)
                            ->required(fn (Get $get): bool => $get('type') === ApprovalStep::USERS),
                    ])
                    ->itemLabel(fn (array $state): string => ($state['type'] ?? null) === ApprovalStep::USERS ? 'Akun tertentu' : 'Admin depo pencatat')
                    ->addActionLabel('Tambah langkah')
                    ->defaultItems(0)
                    ->reorderable()
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('depo')->orderByRaw('depo_id is not null')->orderByRaw('kind is not null'))
            ->paginated(false)
            ->columns([
                TextColumn::make('sentence')
                    ->label('Jalur')
                    ->state(fn (ApprovalRoute $record): string => $record->scopeLabel().': '.$record->stepsLabel())
                    ->description(fn (ApprovalRoute $record): ?string => $record->isDefault() ? 'Jalur bawaan, dipakai bila tidak ada jalur yang lebih khusus.' : null)
                    ->wrap(),
            ])
            ->recordActions([
                EditAction::make()
                    ->modalWidth(Width::TwoExtraLarge),
                DeleteAction::make()
                    ->hidden(fn (ApprovalRoute $record): bool => $record->isDefault()),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageApprovalRoutes::route('/'),
        ];
    }

    /**
     * Satu jalur per depo dan jenis data.
     */
    private static function uniqueScopeRule(Get $get, ?ApprovalRoute $record): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
            $key = ApprovalRoute::scopeKey(filled($value) ? (int) $value : null, filled($get('kind')) ? (string) $get('kind') : null);

            if (ApprovalRoute::query()->where('scope_key', $key)->whereKeyNot($record?->getKey())->exists()) {
                $fail('Jalur untuk depo dan jenis data ini sudah ada. Ubah jalur itu saja.');
            }
        };
    }

    private static function isSuperAdmin(): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(CorrectionApprovers::class)->isSuperAdmin($user);
    }
}
