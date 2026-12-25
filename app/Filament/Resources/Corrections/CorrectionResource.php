<?php

namespace App\Filament\Resources\Corrections;

use App\Filament\Resources\Corrections\Actions\CorrectionActions;
use App\Filament\Resources\Corrections\Pages\ListCorrections;
use App\Models\Correction;
use App\Models\CorrectionStep;
use App\Models\User;
use App\Services\Corrections\CorrectionApprovers;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

/**
 * Menu Perbaikan: perbaikan SJ dan PO yang menunggu keputusan orang ini, dengan nilai lama dan baru, foto, dan
 * langkah persetujuannya. Terlihat oleh siapa saja yang bisa memutuskan sesuatu (lihat CorrectionApprovers).
 */
class CorrectionResource extends Resource
{
    protected static ?string $model = Correction::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static \UnitEnum|string|null $navigationGroup = 'Tracking Order';

    protected static ?string $navigationLabel = 'Perbaikan';

    protected static ?string $modelLabel = 'Perbaikan';

    protected static ?string $pluralModelLabel = 'Perbaikan';

    protected static ?string $slug = 'perbaikan';

    protected static ?int $navigationSort = 3;

    public static function canViewAny(): bool
    {
        $user = auth()->user();

        return $user instanceof User && app(CorrectionApprovers::class)->canDecideAnything($user);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    /**
     * Jumlah perbaikan yang sedang menjadi giliran orang ini.
     */
    public static function getNavigationBadge(): ?string
    {
        $user = auth()->user();
        $count = $user instanceof User ? count(app(CorrectionApprovers::class)->turnIds($user)) : 0;

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    /**
     * Super admin melihat semua; yang lain hanya perbaikan gilirannya dan yang pernah ia putuskan.
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with('steps');
        $user = auth()->user();

        if (! $user instanceof User) {
            return $query->whereRaw('1 = 0');
        }

        $approvers = app(CorrectionApprovers::class);

        if ($approvers->isSuperAdmin($user)) {
            return $query;
        }

        return $query->where(fn (Builder $q) => $q
            ->whereKey($approvers->turnIds($user))
            ->orWhereHas('steps', fn (Builder $steps) => $steps->where('decided_by', $user->id)));
    }

    /**
     * Di ponsel (penyetuju datang dari tautan WhatsApp) baris diketuk untuk membuka detail beserta tombol keputusannya;
     * kolom Diajukan, Pengaju, dan Alasan disembunyikan dan pengaju serta waktunya tampil di bawah nama data.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->recordAction('detail')
            ->emptyStateHeading('Tidak ada perbaikan')
            ->emptyStateDescription('Perbaikan yang menunggu keputusan Anda muncul di sini.')
            ->columns([
                TextColumn::make('created_at')
                    ->label('Diajukan')
                    ->dateTime('d M Y H:i')
                    ->sortable()
                    ->visibleFrom('md'),

                TextColumn::make('record_label')
                    ->label('Data')
                    ->weight('bold')
                    ->description(fn (Correction $record): HtmlString => self::recordDescription($record))
                    ->searchable()
                    ->wrap(),

                TextColumn::make('user_name')
                    ->label('Pengaju')
                    ->description(fn (Correction $record): string => 'Lewat '.(Correction::CHANNEL_LABELS[$record->channel] ?? $record->channel))
                    ->searchable()
                    ->visibleFrom('md'),

                TextColumn::make('reason')
                    ->label('Alasan')
                    ->limit(60)
                    ->tooltip(fn (Correction $record): string => $record->reason)
                    ->wrap()
                    ->visibleFrom('md'),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => Correction::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state): string => Correction::STATUS_COLORS[$state] ?? 'gray')
                    ->description(fn (Correction $record): ?string => self::stepsSummary($record))
                    ->wrap(),
            ])
            ->recordActions([
                CorrectionActions::detail(),
                // Di ponsel ada di kaki modal detail
                CorrectionActions::approve()->extraAttributes(['class' => 'max-md:hidden']),
                CorrectionActions::reject()->extraAttributes(['class' => 'max-md:hidden']),
            ]);
    }

    /**
     * "Giliran: Dewi" selama menunggu, atau keputusan tiap langkah: "Disetujui Rina (langkah Admin depo BANDUNG)".
     */
    public static function stepsSummary(Correction $record): ?string
    {
        if ($record->isPending()) {
            return 'Giliran: '.($record->currentStep()?->label ?? '-');
        }

        return $record->steps
            ->whereIn('status', [CorrectionStep::STATUS_APPROVED, CorrectionStep::STATUS_REJECTED])
            ->map(fn (CorrectionStep $step): string => trim((CorrectionStep::STATUS_LABELS[$step->status] ?? $step->status).' '.$step->decider_name)." (langkah {$step->label})")
            ->implode(' · ') ?: null;
    }

    /**
     * Kolom yang diubah; di layar sempit juga pengaju dan waktunya, karena kolomnya disembunyikan di sana.
     */
    private static function recordDescription(Correction $record): HtmlString
    {
        $changed = $record->isDelete() ? 'Hapus data' : collect($record->changes)->pluck('label')->implode(', ');
        $who = $record->user_name.', '.$record->created_at?->translatedFormat('d M Y H:i');

        return new HtmlString(e($changed).'<span class="block md:hidden">'.e($who).'</span>');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCorrections::route('/'),
        ];
    }
}
