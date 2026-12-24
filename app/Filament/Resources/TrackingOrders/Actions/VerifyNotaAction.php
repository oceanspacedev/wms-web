<?php

namespace App\Filament\Resources\TrackingOrders\Actions;

use App\Jobs\VerifyTrackingOrderNotaJob;
use App\Models\TrackingOrder;
use App\Models\TrackingOrderRevision;
use App\Services\NotaOcr\NotaOcrSettings;
use App\Services\NotaOcr\NotaProviderUnavailable;
use App\Services\TrackingOrderNotaVerificationService;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;

/**
 * Tombol "Verifikasi Nota": foto nota dibaca ulang AI, kolom yang salah diperbaiki,
 * nilai lama tersimpan di tab Verifikasi Nota.
 */
class VerifyNotaAction
{
    public static function make(): Action
    {
        return Action::make('verifyNota')
            ->label('Verifikasi Nota')
            ->icon(Heroicon::OutlinedSparkles)
            ->color('gray')
            ->visible(fn (TrackingOrder $record): bool => app(NotaOcrSettings::class)->isEnabled()
                && filled($record->foto_nota_sj)
                && (auth()->user()?->can('update', $record) ?? false))
            // Konfirmasi hanya bila sudah pernah dibaca AI: membaca ulang memakai token lagi
            ->requiresConfirmation(fn (TrackingOrder $record): bool => self::alreadyRead($record))
            ->modalDescription('Surat jalan ini sudah pernah dibaca AI. Membaca ulang memakai token lagi.')
            ->action(function (TrackingOrder $record, $livewire, TrackingOrderNotaVerificationService $service, NotaOcrSettings $settings): void {
                try {
                    $revision = $service->verify($record, auth()->user());
                } catch (NotaProviderUnavailable $exception) {
                    $settings->recordProviderRefusal($exception->getMessage());

                    Notification::make()
                        ->danger()
                        ->title('AI sedang tidak bisa dipakai')
                        ->body($exception->getMessage().' SJ ini tidak diubah dan tetap antre.')
                        ->persistent()
                        ->send();

                    return;
                }

                $settings->clearProviderRefusal();

                self::notify($revision);

                $record->refresh();
                if (method_exists($livewire, 'refreshFormData')) {
                    $livewire->refreshFormData(array_keys($record->getAttributes()));
                }
            });
    }

    public static function makeBulk(): BulkAction
    {
        return BulkAction::make('verifyNota')
            ->label('Verifikasi Nota')
            ->visible(fn (): bool => app(NotaOcrSettings::class)->isEnabled())
            ->icon(Heroicon::OutlinedSparkles)
            ->requiresConfirmation()
            ->deselectRecordsAfterCompletion()
            ->modalDescription('SJ yang sudah pernah dibaca AI dilewati supaya token tidak terpakai dua kali.')
            ->action(function (Collection $records): void {
                $eligible = $records->filter(fn (TrackingOrder $order): bool => filled($order->foto_nota_sj) && (auth()->user()?->can('update', $order) ?? false));
                $queued = $eligible
                    ->reject(fn (TrackingOrder $order): bool => self::alreadyRead($order))
                    ->each(fn (TrackingOrder $order) => VerifyTrackingOrderNotaJob::dispatch($order->id, auth()->id()))
                    ->count();
                $skipped = $eligible->count() - $queued;

                Notification::make()
                    ->title("{$queued} SJ masuk antrean")
                    ->body($skipped > 0 ? "{$skipped} SJ dilewati karena sudah pernah dibaca AI." : null)
                    ->success()
                    ->send();
            });
    }

    /** Sudah ada hasil bacaan AI (bukan gagal / dikembalikan), jadi membaca ulang hanya mengulang biaya. */
    private static function alreadyRead(TrackingOrder $order): bool
    {
        return $order->nota_verified_at !== null
            && ! in_array($order->nota_verification_status, [null, TrackingOrderRevision::STATUS_FAILED, TrackingOrderRevision::STATUS_REVERTED], true);
    }

    private static function notify(TrackingOrderRevision $revision): void
    {
        $applied = collect($revision->appliedChanges())->pluck('label')->implode(', ');

        $notification = match ($revision->status) {
            TrackingOrderRevision::STATUS_APPLIED => Notification::make()->success()->title('Diperbaiki')->body($applied),
            TrackingOrderRevision::STATUS_NO_CHANGE => Notification::make()->success()->title('Sudah sesuai foto'),
            TrackingOrderRevision::STATUS_NEEDS_REVIEW => Notification::make()->warning()->title('Perlu dicek')->body($applied !== '' ? "Sudah diperbaiki: {$applied}" : null),
            default => Notification::make()->danger()->title('Verifikasi nota gagal')->body($revision->error_message),
        };

        $notification->send();
    }
}
