<?php

namespace App\Filament\Resources\TrackingOrders\RelationManagers;

use App\Models\TrackingOrder;
use App\Models\TrackingOrderRevision;
use App\Services\TrackingOrderNotaVerificationService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Tab Verifikasi Nota: perbaikan surat jalan oleh sistem AI dari foto nota: nilai sebelum/sesudah tiap kolom,
 * provider & model yang membaca, dan tombol untuk mengembalikan perbaikan.
 *
 * @property TrackingOrder $ownerRecord
 */
class RevisionsRelationManager extends RelationManager
{
    protected static string $relationship = 'revisions';

    protected static ?string $title = 'Verifikasi Nota';

    protected static string|BackedEnum|null $icon = Heroicon::OutlinedClock;

    public function isReadOnly(): bool
    {
        return true;
    }

    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        /** @var TrackingOrder $ownerRecord */
        $count = $ownerRecord->revisions()->count();

        return $count > 0 ? (string) $count : null;
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(null)
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('user:id,name'))
            ->defaultSort('id', 'desc')
            ->paginated([10, 25])
            ->emptyStateHeading('Belum pernah diperbaiki')
            ->emptyStateDescription('Klik Verifikasi Nota untuk membaca ulang foto dan memperbaiki isian.')
            ->columns([
                TextColumn::make('created_at')
                    ->label('Waktu')
                    ->dateTime('d M Y H:i'),

                TextColumn::make('source')
                    ->label('Jenis')
                    ->formatStateUsing(fn (string $state): string => TrackingOrderRevision::SOURCE_LABELS[$state] ?? $state),

                TextColumn::make('status')
                    ->label('Hasil')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => TrackingOrderRevision::STATUS_LABELS[$state] ?? $state)
                    ->color(fn (string $state): string => TrackingOrderRevision::STATUS_COLORS[$state] ?? 'gray'),

                TextColumn::make('summary')
                    ->label('Kolom diperbaiki')
                    ->state(fn (TrackingOrderRevision $record): string => collect($record->appliedChanges())->pluck('label')->implode(', ') ?: ($record->error_message ?? '-'))
                    ->wrap(),

                TextColumn::make('model')
                    ->label('AI')
                    ->state(fn (TrackingOrderRevision $record): ?string => $record->provider ? "{$record->provider} · {$record->model}" : null)
                    ->placeholder('-')
                    ->color('gray'),

                TextColumn::make('user.name')
                    ->label('Oleh')
                    ->placeholder('Sistem'),
            ])
            ->recordActions([
                Action::make('detail')
                    ->label('Detail')
                    ->icon(Heroicon::OutlinedEye)
                    ->modalHeading('Detail Perbaikan')
                    ->modalWidth(Width::FiveExtraLarge)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Tutup')
                    ->modalContent(fn (TrackingOrderRevision $record): View => view('filament.tracking-orders.revision-changes', ['revision' => $record])),

                Action::make('revert')
                    ->label('Kembalikan')
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->color('warning')
                    ->visible(fn (TrackingOrderRevision $record): bool => $record->canBeReverted() && (auth()->user()?->can('update', $this->ownerRecord) ?? false))
                    ->requiresConfirmation()
                    ->modalHeading('Kembalikan ke isian sebelumnya?')
                    ->modalDescription('Kolom yang diperbaiki verifikasi nota ini dikembalikan ke nilai sebelumnya. Kolom yang sudah diubah lagi sesudahnya tidak disentuh.')
                    ->action(function (TrackingOrderRevision $record, TrackingOrderNotaVerificationService $service): void {
                        $service->revert($record, auth()->user());

                        Notification::make()->success()->title('Perbaikan dikembalikan')->send();

                        $this->redirect(request()->header('Referer') ?? url()->current());
                    }),
            ]);
    }
}
