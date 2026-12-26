<?php

namespace App\Services;

use App\Models\Correction;
use App\Models\DealerReturn;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class WhatsAppNotificationService
{
    public function __construct(
        private WhatsAppGateway $gateway,
        private WhatsAppMessageBuilder $messages,
        private DealerReturnDocument $documents,
    ) {}

    public function sendOtp(string $target, string $otp, ?string $customMessage = null): void
    {
        if (app()->environment('testing') && blank(config('services.whatsapp_gateway.token'))) {
            return;
        }

        if (! $this->gateway->send($target, $customMessage ?? $this->messages->otpMessage($otp))) {
            throw new RuntimeException('Gagal mengirim OTP WhatsApp.');
        }
    }

    public function sendDealerReturnOtp(string $target, string $otp): void
    {
        $this->sendOtp($target, $otp, $this->messages->dealerReturnOtpMessage($otp));
    }

    public function sendDealerReturnSubmitted(string $target, DealerReturn $claim): void
    {
        if (app()->environment('testing') && blank(config('services.whatsapp_gateway.url'))) {
            return;
        }

        if (! $this->gateway->send($target, $this->messages->dealerReturnSubmittedMessage($claim))) {
            throw new RuntimeException('Gagal mengirim notifikasi pengajuan retur ke WhatsApp.');
        }
    }

    public function sendDealerReturnReviewed(string $target, DealerReturn $claim, string $status, ?string $note = null): void
    {
        if (app()->environment('testing') && blank(config('services.whatsapp_gateway.url'))) {
            return;
        }

        $formSent = match ($status) {
            DealerReturn::AWAITING_SIGNATURES => $this->sendReturnForm($target, $claim),
            'completed' => isset($claim->evidence['final_form']) && $this->sendFinalForm($target, $claim),
            default => false,
        };
        $message = $this->messages->dealerReturnReviewedMessage($claim, $status, $note, $formSent);

        if (! $this->gateway->send($target, $message)) {
            throw new RuntimeException('Gagal mengirim notifikasi status retur ke WhatsApp.');
        }
    }

    private function sendFinalForm(string $target, DealerReturn $claim): bool
    {
        try {
            $contents = Storage::disk('local')->get($claim->evidence['final_form']);
            if (! $contents) {
                throw new RuntimeException('Formulir final tidak tersedia.');
            }

            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);

            return match ($mime) {
                'application/pdf' => $this->gateway->sendPdf($target, $claim->finalFormName(), $contents),
                'image/jpeg', 'image/png' => $this->gateway->sendImage($target, $claim->finalFormName(), $contents, $mime),
                default => false,
            };
        } catch (Throwable $exception) {
            Log::warning('Gagal memuat formulir final untuk WhatsApp.', [
                'dealer_return_id' => $claim->id, 'error' => $exception::class,
            ]);

            return false;
        }
    }

    private function sendReturnForm(string $target, DealerReturn $claim): bool
    {
        try {
            return $this->gateway->sendPdf($target, 'Formulir Retur '.$claim->number().'.pdf', $this->documents->pdf($claim));
        } catch (Throwable $exception) {
            Log::warning('Gagal menyiapkan PDF retur untuk WhatsApp.', [
                'dealer_return_id' => $claim->id,
                'error' => $exception::class,
            ]);

            return false;
        }
    }

    public function sendAccountActivated(string $target, User $user, ?string $password = null): void
    {
        if (app()->environment('testing') && blank(config('services.whatsapp_gateway.token'))) {
            return;
        }

        if (! $this->gateway->send($target, $this->messages->accountActivatedMessage($user, $password))) {
            throw new RuntimeException('Gagal mengirim notifikasi WhatsApp akun aktif.');
        }
    }

    /**
     * Perbaikan menunggu keputusan penerima pesan ini.
     */
    public function sendCorrectionTurn(string $target, Correction $correction, string $url): void
    {
        $this->sendOrFail($target, $this->messages->correctionTurnMessage($correction, $url), 'Gagal mengirim WhatsApp perbaikan yang menunggu persetujuan.');
    }

    /**
     * Keputusan akhir untuk pengaju perbaikan.
     */
    public function sendCorrectionDecided(string $target, Correction $correction): void
    {
        $this->sendOrFail($target, $this->messages->correctionDecidedMessage($correction), 'Gagal mengirim WhatsApp keputusan perbaikan.');
    }

    private function sendOrFail(string $target, string $message, string $failure): void
    {
        if (app()->environment('testing') && blank(config('services.whatsapp_gateway.token'))) {
            return;
        }

        if (! $this->gateway->send($target, $message)) {
            throw new RuntimeException($failure);
        }
    }
}
