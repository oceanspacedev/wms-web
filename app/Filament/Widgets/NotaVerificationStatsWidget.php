<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\TrackingOrders\TrackingOrderResource;
use App\Models\TrackingOrder;
use App\Models\TrackingOrderRevision;
use App\Models\User;
use App\Services\NotaOcr\NotaOcrSettings;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Carbon;

/**
 * Ringkasan verifikasi nota surat jalan di halaman Pengaturan AI (tidak tampil di dashboard).
 */
class NotaVerificationStatsWidget extends StatsOverviewWidget
{
    protected static bool $isDiscovered = false;

    protected ?string $pollingInterval = null;

    /**
     * Langsung dirender bersama halaman: placeholder lazy lebih pendek dari statistiknya, jadi saat statistik
     * termuat (sering baru bersama klik Simpan) panel Provider AI dan Verifikasi Nota terdorong turun.
     */
    protected static bool $isLazy = false;

    /**
     * @return array<Stat>
     */
    protected function getStats(): array
    {
        $withPhoto = TrackingOrder::query()->withNotaPhoto();
        $user = auth()->user();
        $settings = app(NotaOcrSettings::class);
        $lastRunAt = $settings->lastRunAt();
        $refusal = $settings->lastProviderRefusal();
        $toCheck = $user instanceof User
            ? TrackingOrder::query()->visibleTo($user)->where('nota_verification_status', TrackingOrderRevision::STATUS_NEEDS_REVIEW)->count()
            : 0;

        return [
            Stat::make('Antre', number_format(TrackingOrder::query()->awaitingNotaVerification()->count(), 0, ',', '.'))
                // Provider yang menolak menghentikan antrean, jadi alasannya lebih penting dari waktu putaran
                ->description(match (true) {
                    $refusal !== null => 'AI menolak '.Carbon::parse($refusal['at'])->locale('id')->diffForHumans().': '.str($refusal['message'])->limit(120),
                    $lastRunAt !== null => 'Putaran otomatis terakhir '.Carbon::parse($lastRunAt)->locale('id')->diffForHumans(),
                    default => 'Belum dibaca AI',
                })
                ->color($refusal !== null ? 'danger' : null)
                ->icon(Heroicon::OutlinedQueueList),
            Stat::make('Perlu dicek', number_format($toCheck, 0, ',', '.'))
                ->description('Buka daftar surat jalan')
                ->descriptionIcon(Heroicon::ArrowRight)
                ->color('warning')
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->url(TrackingOrderResource::getUrl('index', [
                    'filters' => ['nota_verification_status' => ['value' => TrackingOrderRevision::STATUS_NEEDS_REVIEW]],
                ])),
            Stat::make('Diperbaiki', number_format((clone $withPhoto)->whereIn('nota_verification_status', [TrackingOrderRevision::STATUS_APPLIED, TrackingOrderRevision::STATUS_REVIEWED])->count(), 0, ',', '.'))
                ->color('success')
                ->icon(Heroicon::OutlinedSparkles),
            Stat::make('Gagal', number_format((clone $withPhoto)->where('nota_verification_status', TrackingOrderRevision::STATUS_FAILED)->count(), 0, ',', '.'))
                ->color('danger')
                ->icon(Heroicon::OutlinedXCircle),
        ];
    }
}
