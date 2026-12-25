<?php

namespace App\Filament\Resources\Corrections\Actions;

use App\Models\PurchaseOrder;
use App\Models\TrackingOrder;
use App\Models\User;
use App\Services\Corrections\CorrectionRefused;
use App\Services\Corrections\CorrectionService;
use Closure;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;

/**
 * Hapus SJ atau penerimaan PO dari panel: wajib alasan, isinya tersimpan di riwayat, dan mengikuti jalur
 * persetujuan yang sama dengan perbaikan. Tetap DeleteAction/DeleteBulkAction supaya izin dan arah halamannya
 * mengikuti resource.
 */
class CorrectionDeleteActions
{
    /**
     * @param  (Closure(Collection<int, TrackingOrder|PurchaseOrder>): ?string)|null  $warning  peringatan tambahan
     */
    public static function single(?Closure $warning = null): DeleteAction
    {
        return DeleteAction::make()
            ->modalDescription(fn (TrackingOrder|PurchaseOrder $record): string => self::description(collect([$record]), $warning))
            ->schema([self::reasonField()])
            ->action(function (DeleteAction $action, TrackingOrder|PurchaseOrder $record, array $data): void {
                try {
                    $correction = app(CorrectionService::class)->submitDelete($record, self::user(), $data['reason'] ?? null);
                } catch (CorrectionRefused $refused) {
                    Notification::make()->danger()->title('Belum dihapus')->body($refused->getMessage())->persistent()->send();

                    return;
                }

                if ($correction->isPending()) {
                    Notification::make()
                        ->warning()
                        ->title('Penghapusan dikirim. Menunggu persetujuan.')
                        ->body('Menunggu '.$correction->currentStep()?->label.'. Data belum terhapus sampai disetujui.')
                        ->persistent()
                        ->send();

                    return;
                }

                $action->successNotificationTitle('Data dihapus');
                $action->success();
            });
    }

    /**
     * @param  (Closure(Collection<int, TrackingOrder|PurchaseOrder>): ?string)|null  $warning  peringatan tambahan
     */
    public static function bulk(?Closure $warning = null): DeleteBulkAction
    {
        return DeleteBulkAction::make()
            ->modalDescription(fn (Collection $records): string => self::description($records, $warning))
            ->schema([self::reasonField()])
            ->action(function (Collection $records, array $data): void {
                $service = app(CorrectionService::class);
                $applied = 0;
                $pending = 0;
                $refused = [];

                foreach ($records as $record) {
                    try {
                        $service->submitDelete($record, self::user(), $data['reason'] ?? null)->isPending() ? $pending++ : $applied++;
                    } catch (CorrectionRefused $exception) {
                        $refused[] = $record->correctionLabel().': '.$exception->getMessage();
                    }
                }

                $lines = array_filter([
                    $applied > 0 ? "{$applied} data dihapus." : null,
                    $pending > 0 ? "{$pending} data menunggu persetujuan sebelum terhapus." : null,
                    ...$refused,
                ]);

                $notification = Notification::make()->body(implode("\n", $lines))->persistent($pending > 0 || $refused !== []);

                match (true) {
                    $refused !== [] => $notification->danger()->title($applied + $pending > 0 ? 'Sebagian belum dihapus' : 'Belum dihapus'),
                    $pending > 0 => $notification->warning()->title('Penghapusan dikirim'),
                    default => $notification->success()->title('Data dihapus'),
                };

                $notification->send();
            });
    }

    private static function reasonField(): Textarea
    {
        return Textarea::make('reason')
            ->label('Alasan penghapusan')
            ->required()
            ->minLength(CorrectionService::REASON_MIN)
            ->maxLength(CorrectionService::REASON_MAX)
            ->rows(2)
            ->placeholder('Contoh: Data dobel, sudah dicatat di SJ lain');
    }

    /**
     * @param  Collection<int, TrackingOrder|PurchaseOrder>  $records
     * @param  (Closure(Collection<int, TrackingOrder|PurchaseOrder>): ?string)|null  $warning
     */
    private static function description(Collection $records, ?Closure $warning): string
    {
        return collect([
            $warning !== null ? $warning($records) : null,
            'Isinya tetap tersimpan di riwayat perbaikan. Bila perlu persetujuan, data baru terhapus setelah disetujui.',
        ])->filter()->implode(' ');
    }

    private static function user(): User
    {
        /** @var User */
        return auth()->user();
    }
}
