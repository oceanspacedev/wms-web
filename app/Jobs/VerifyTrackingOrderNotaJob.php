<?php

namespace App\Jobs;

use App\Models\TrackingOrder;
use App\Models\User;
use App\Services\NotaOcr\NotaOcrSettings;
use App\Services\NotaOcr\NotaProviderUnavailable;
use App\Services\TrackingOrderNotaVerificationService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Verifikasi satu surat jalan terhadap foto notanya di belakang layar (aksi massal / command).
 * Masalah foto tercatat sebagai riwayat "Gagal"; provider yang menolak membiarkan SJ tetap antre. Job tidak diulang.
 */
class VerifyTrackingOrderNotaJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Satu foto dibaca satu provider; batas waktu menunggu jawaban AI. */
    public int $timeout = 300;

    public int $tries = 1;

    public function __construct(
        public int $trackingOrderId,
        public ?int $userId = null,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->trackingOrderId;
    }

    public function handle(TrackingOrderNotaVerificationService $service, NotaOcrSettings $settings): void
    {
        // Dimatikan setelah masuk antrian: lewati, surat jalan tetap "belum diverifikasi"
        if (! $settings->isEnabled()) {
            return;
        }

        $order = TrackingOrder::query()->find($this->trackingOrderId);

        if ($order === null) {
            return;
        }

        try {
            $service->verify($order, $this->userId !== null ? User::query()->find($this->userId) : null);
            $settings->clearProviderRefusal();
        } catch (NotaProviderUnavailable $exception) {
            // Surat jalan tetap antre; putaran cron berikutnya mencobanya lagi
            $settings->recordProviderRefusal($exception->getMessage());
            Log::warning('Verifikasi nota dilewati: provider AI menolak atau tidak bisa dihubungi', [
                'tracking_order_id' => $order->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
