<?php

namespace App\Services;

use App\Models\Correction;
use App\Models\User;

class WhatsAppMessageBuilder
{
    public function otpMessage(string $otp): string
    {
        $minutes = max(1, (int) ceil(((int) config('services.whatsapp.otp_expires_in', 300)) / 60));
        $appName = (string) config('app.name');

        return "Kode masuk {$appName}: {$otp}. Berlaku {$minutes} menit. Jangan bagikan kode ini kepada siapa pun.";
    }

    /**
     * Pesan sambutan untuk user baru: nomor WhatsApp sudah bisa dipakai login aplikasi mobile, link download,
     * dan langkah login. Format tebal memakai *teks* WhatsApp; link berdiri sendiri di satu baris
     * (tanpa titik di belakang) supaya tidak ikut terbaca sebagai bagian URL.
     * Kalau $password diisi, username dan password awal ikut dikirim sebagai cara login kedua.
     */
    public function accountActivatedMessage(User $user, ?string $password = null): string
    {
        $appName = (string) config('services.wms_app.name', 'WMS');
        $name = filled($user->name) ? (string) $user->name : 'User';
        $credentials = filled($password) ? [
            'Bisa juga login dengan username dan password:',
            'Username: *'.($user->username ?? $user->email).'*',
            "Password: *{$password}*",
            '_Jangan bagikan password ini kepada siapa pun._',
            '',
        ] : [];

        return implode("\n", [
            "Halo *{$name}*,",
            '',
            "Nomor WhatsApp Anda sudah terdaftar di *{$appName}* dan bisa digunakan untuk login aplikasi.",
            '',
            'Silakan download aplikasinya terlebih dahulu:',
            '',
            '*Android (Play Store)*',
            $this->linkOrFallback('services.wms_app.playstore_url', 'Minta link Play Store ke admin'),
            '',
            '*iPhone (TestFlight)*',
            $this->linkOrFallback('services.wms_app.testflight_url', 'Minta undangan TestFlight ke admin'),
            '_Install aplikasi TestFlight dari App Store terlebih dahulu._',
            '',
            '*Cara login:*',
            '1. Buka aplikasi setelah terpasang.',
            '2. Masukkan nomor WhatsApp ini.',
            '3. Masukkan kode OTP yang dikirim ke WhatsApp Anda.',
            '',
            ...$credentials,
            'Terima kasih.',
        ]);
    }

    /**
     * Perbaikan yang sekarang menunggu keputusan penerima: data, pengaju, alasan, kolom yang diubah, dan link menu Perbaikan.
     */
    public function correctionTurnMessage(Correction $correction, string $url): string
    {
        $what = $correction->isDelete() ? 'Hapus data' : collect($correction->changes)->pluck('label')->implode(', ');

        return implode("\n", [
            'Ada perbaikan data yang menunggu persetujuan Anda.',
            '',
            "*{$correction->record_label}*",
            "Diajukan: {$correction->user_name}",
            "Alasan: {$correction->reason}",
            "Yang diubah: {$what}",
            '',
            'Setujui atau tolak di menu Perbaikan:',
            $url,
        ]);
    }

    /**
     * Keputusan akhir untuk pengaju: disetujui atau ditolak, oleh siapa, dan catatannya.
     */
    public function correctionDecidedMessage(Correction $correction): string
    {
        $decision = $correction->status === Correction::STATUS_APPROVED ? 'disetujui' : 'ditolak';

        return implode("\n", array_filter([
            "Perbaikan *{$correction->record_label}* {$decision} oleh {$correction->reviewer_name}.",
            filled($correction->review_note) ? "Catatan: {$correction->review_note}" : null,
            $correction->status === Correction::STATUS_REJECTED ? 'Silakan perbaiki dan kirim ulang bila perlu.' : null,
        ]));
    }

    private function linkOrFallback(string $configKey, string $fallback): string
    {
        $url = trim((string) config($configKey, ''));

        return $url !== '' ? $url : $fallback;
    }
}
