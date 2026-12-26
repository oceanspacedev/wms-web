<?php

namespace App\Jobs;

use App\Models\DealerReturn;
use App\Services\WhatsAppNotificationService;
use App\Support\WhatsAppNumber;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Kirim notifikasi WhatsApp kepada dealer saat status retur berubah.
 * Kegagalan pengiriman hanya dicatat ke log agar tidak menggagalkan pengajuan maupun keputusan admin.
 */
class SendDealerReturnWhatsAppJob implements ShouldQueue
{
    use Queueable;

    public const EVENT_SUBMITTED = 'submitted';

    public const EVENT_REVIEWED = 'reviewed';

    public int $maxExceptions = 1;

    public int $timeout = 55;

    public bool $failOnTimeout = true;

    public function __construct(
        public int $dealerReturnId,
        public string $event,
        public ?string $note = null,
        public ?string $status = null,
    ) {
        if (app()->isLocal() && config('queue.default') === 'database') {
            $this->onConnection('deferred');
        }
    }

    public function handle(WhatsAppNotificationService $whatsApp): void
    {
        $claim = DealerReturn::query()->find($this->dealerReturnId);

        if (! $claim || blank($claim->phone)) {
            return;
        }

        if (($this->event === self::EVENT_SUBMITTED && $claim->status !== 'pending')
            || (isset($this->status) && $this->status !== $claim->status)) {
            return;
        }

        $number = WhatsAppNumber::normalize((string) $claim->phone);

        if (! WhatsAppNumber::isValid($number)) {
            return;
        }

        try {
            if ($this->event === self::EVENT_SUBMITTED) {
                $whatsApp->sendDealerReturnSubmitted($number, $claim);

                return;
            }

            if ($this->event === self::EVENT_REVIEWED) {
                $whatsApp->sendDealerReturnReviewed($number, $claim, $claim->status, $this->note);
            }
        } catch (Throwable $exception) {
            Log::warning('Gagal mengirim notifikasi WhatsApp retur dealer', [
                'dealer_return_id' => $claim->id,
                'event' => $this->event,
                'whatsapp_last4' => substr($number, -4),
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
