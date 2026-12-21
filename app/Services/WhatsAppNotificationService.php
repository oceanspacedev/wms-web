<?php

namespace App\Services;

use App\Models\DealerReturn;
use App\Models\User;
use RuntimeException;

class WhatsAppNotificationService
{
    public function __construct(
        private WhatsAppGateway $gateway,
        private WhatsAppMessageBuilder $messages,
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
        if (app()->environment('testing') && blank(config('services.whatsapp_gateway.token'))) {
            return;
        }

        if (! $this->gateway->send($target, $this->messages->dealerReturnSubmittedMessage($claim))) {
            throw new RuntimeException('Gagal mengirim notifikasi pengajuan retur ke WhatsApp.');
        }
    }

    public function sendDealerReturnReviewed(string $target, DealerReturn $claim, string $status, ?string $note = null): void
    {
        if (app()->environment('testing') && blank(config('services.whatsapp_gateway.token'))) {
            return;
        }

        if (! $this->gateway->send($target, $this->messages->dealerReturnReviewedMessage($claim, $status, $note))) {
            throw new RuntimeException('Gagal mengirim notifikasi status retur ke WhatsApp.');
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
}
