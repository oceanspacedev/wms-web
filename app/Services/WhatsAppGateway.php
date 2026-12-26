<?php

namespace App\Services;

use App\Support\WhatsAppNumber;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class WhatsAppGateway
{
    public const MESSAGES_PATH = '/api/v1/messages';

    private const ATTACHMENTS_PATH = '/api/v1/attachments';

    public function send(string $phoneNumber, string $message): bool
    {
        return $this->deliver($phoneNumber, $message);
    }

    public function sendPdf(string $phoneNumber, string $filename, string $pdf): bool
    {
        return $this->deliver($phoneNumber, $pdf, $filename);
    }

    public function sendImage(string $phoneNumber, string $filename, string $image, string $mimeType): bool
    {
        return in_array($mimeType, ['image/jpeg', 'image/png'], true)
            && $this->deliver($phoneNumber, $image, $filename, $mimeType);
    }

    private function deliver(string $phoneNumber, string $content, ?string $filename = null, string $mimeType = 'application/pdf'): bool
    {
        $target = WhatsAppNumber::normalize($phoneNumber);

        if (! WhatsAppNumber::isValid($target)) {
            Log::error('Gagal mengirim pesan WhatsApp: nomor tujuan tidak valid.', [
                'whatsapp_last4' => substr($target, -4),
            ]);

            return false;
        }

        $url = config('services.whatsapp_gateway.url');
        $token = config('services.whatsapp_gateway.token');

        if (! is_string($url) || trim($url) === '') {
            Log::error('WAG_URL tidak diatur di file .env');

            return false;
        }

        if (! is_string($token) || trim($token) === '') {
            Log::error('WAG_TOKEN tidak diatur di file .env');

            return false;
        }

        $token = preg_replace('/^Bearer\s+/i', '', trim($token)) ?? trim($token);
        $baseUrl = Str::chopEnd(rtrim($url, '/'), self::MESSAGES_PATH);

        try {
            if ($filename !== null) {
                $upload = $this->request($token)
                    ->attach('file', $content, $filename, ['Content-Type' => $mimeType])
                    ->post($baseUrl.self::ATTACHMENTS_PATH);
                $attachmentId = $upload->json('data.id');

                if (! $upload->successful() || ! is_string($attachmentId) || blank($attachmentId)) {
                    Log::warning('Gagal mengunggah lampiran ke WAG.', ['status' => $upload->status()]);

                    return false;
                }

                $message = ['type' => $mimeType === 'application/pdf' ? 'document' : 'image', 'attachment' => ['id' => $attachmentId]];
            } else {
                $message = ['type' => 'text', 'text' => $content];
            }

            $response = $this->request($token)->post($baseUrl.self::MESSAGES_PATH, [
                'recipient' => [
                    'type' => 'phone',
                    'value' => $target,
                ],
                'message' => $message,
                'purpose' => 'notification',
                'mode' => 'sync',
                'route_key' => 'default',
                'client_reference' => 'wms',
            ]);
        } catch (\Throwable $exception) {
            Log::error('Gagal mengirim pesan WhatsApp via WAG.', [
                'whatsapp_last4' => substr($target, -4),
                'error' => $exception::class,
            ]);

            return false;
        }

        if (! $response->successful()) {
            Log::error('Gagal mengirim pesan WhatsApp via WAG.', [
                'whatsapp_last4' => substr($target, -4),
                'status' => $response->status(),
            ]);

            return false;
        }

        return true;
    }

    private function request(string $token): PendingRequest
    {
        $caBundle = trim((string) config('services.whatsapp_gateway.ca_bundle', ''));

        return Http::acceptJson()
            ->withoutRedirecting()
            ->when($caBundle !== '', fn (PendingRequest $request): PendingRequest => $request->withOptions(['verify' => $caBundle]))
            ->withToken($token)
            ->connectTimeout((float) config('services.whatsapp_gateway.connect_timeout', 5))
            ->timeout((float) config('services.whatsapp_gateway.timeout', 15))
            ->withHeaders(['Idempotency-Key' => 'wms-'.Str::uuid()]);
    }
}
