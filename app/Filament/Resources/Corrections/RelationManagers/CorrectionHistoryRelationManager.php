<?php

namespace App\Filament\Resources\Corrections\RelationManagers;

use App\Filament\Resources\Corrections\Actions\CorrectionActions;
use App\Filament\Resources\Corrections\CorrectionResource;
use App\Models\Correction;
use App\Models\PurchaseOrder;
use App\Models\TrackingOrder;
use BackedEnum;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\On;

/**
 * Tab Riwayat Perubahan di SJ dan PO: perbaikan oleh orang (aplikasi dan panel), siapa, kapan, kenapa, nilai
 * lama dan baru, dan jalur persetujuannya. Pengaju bisa membatalkan yang masih menunggu. Perbaikan AI dari foto
 * nota ada di tab Verifikasi Nota.
 *
 * @property TrackingOrder|PurchaseOrder $ownerRecord
 */
class CorrectionHistoryRelationManager extends RelationManager
{
    protected static string $relationship = 'corrections';

    protected static ?string $title = 'Riwayat Perubahan';

    protected static string|BackedEnum|null $icon = Heroicon::OutlinedPencilSquare;

    /** Livewire event dari halaman ubah setelah menyimpan perbaikan. */
    public const SAVED = 'correction-saved';

    public function isReadOnly(): bool
    {
        return true;
    }

    /**
     * Muat ulang barisnya setelah halaman menyimpan atau setelah sebuah perbaikan diputuskan atau dibatalkan.
     */
    #[On(self::SAVED)]
    #[On(CorrectionActions::DECIDED)]
    public function refreshHistory(): void {}

    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        /** @var TrackingOrder|PurchaseOrder $ownerRecord */
        $count = $ownerRecord->corrections()->count();

        return $count > 0 ? (string) $count : null;
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(null)
            ->recordAction('detail')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('steps'))
            ->defaultSort('id', 'desc')
            ->paginated([10, 25])
            ->emptyStateHeading('Belum pernah diubah')
            ->emptyStateDescription('Setiap perubahan dari aplikasi atau panel tercatat di sini beserta alasannya.')
            ->columns([
                TextColumn::make('created_at')
                    ->label('Waktu')
                    ->dateTime('d M Y H:i'),

                TextColumn::make('user_name')
                    ->label('Oleh')
                    ->description(fn (Correction $record): string => 'Lewat '.(Correction::CHANNEL_LABELS[$record->channel] ?? $record->channel)),

                TextColumn::make('summary')
                    ->label('Yang diubah')
                    ->state(fn (Correction $record): string => $record->isDelete() ? 'Hapus data' : collect($record->changes)->pluck('label')->implode(', '))
                    ->wrap(),

                TextColumn::make('reason')
                    ->label('Alasan')
                    ->limit(60)
                    ->tooltip(fn (Correction $record): string => $record->reason)
                    ->wrap(),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => Correction::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state): string => Correction::STATUS_COLORS[$state] ?? 'gray')
                    ->description(fn (Correction $record): ?string => CorrectionResource::stepsSummary($record))
                    ->wrap(),
            ])
            ->recordActions([
                CorrectionActions::detail(),
                CorrectionActions::approve()->extraAttributes(['class' => 'max-md:hidden']),
                CorrectionActions::reject()->extraAttributes(['class' => 'max-md:hidden']),
                CorrectionActions::cancel()->extraAttributes(['class' => 'max-md:hidden']),
            ]);
    }
}
