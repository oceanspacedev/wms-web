<?php

namespace App\Services;

use App\Models\Correction;
use App\Models\DealerReturn;
use App\Models\User;
use Illuminate\Support\Facades\URL;

class WhatsAppMessageBuilder
{
    public function otpMessage(string $otp): string
    {
        $minutes = max(1, (int) ceil(((int) config('services.whatsapp.otp_expires_in', 300)) / 60));
        $appName = (string) config('app.name');

        return "Kode masuk {$appName}: {$otp}. Berlaku {$minutes} menit. Jangan bagikan kode ini kepada siapa pun.";
    }

    public function dealerReturnOtpMessage(string $otp): string
    {
        $minutes = max(1, (int) ceil(((int) config('services.whatsapp.otp_expires_in', 300)) / 60));

        return "Kode cek status retur WMS: *{$otp}*. Berlaku {$minutes} menit. Jangan bagikan kode ini kepada siapa pun.";
    }

    public function dealerReturnSubmittedMessage(DealerReturn $claim): string
    {
        return implode("\n", [
            "Halo *{$claim->pic}* ({$claim->dealer}),",
            '',
            "Pengajuan retur *{$claim->number()}* sudah kami terima.",
            "Unit: *{$claim->unitName()}*".($claim->category ? " ({$claim->categoryLabel()})" : ''),
            'Status: *'.DealerReturn::STATUSES[$claim->status].'*',
            'Tunggu verifikasi admin gudang. Jika disetujui, kami akan mengirim tautan konfirmasi melalui WhatsApp.',
            '',
            'Cek status pengajuan Anda melalui tautan berikut:',
            route('returns.status', $claim->token),
            '',
            'Atau masuk kapan saja menggunakan nomor WhatsApp ini di:',
            route('returns.track'),
        ]);
    }

    public function dealerReturnReviewedMessage(DealerReturn $claim, string $status, ?string $note = null): string
    {
        $lines = [
            "Halo *{$claim->pic}* ({$claim->dealer}),",
            '',
            "Update status pengajuan retur *{$claim->number()}* ({$claim->unitName()}):",
            'Status: *'.(DealerReturn::STATUSES[$status] ?? $status).'*',
        ];

        if ($status === DealerReturn::AWAITING_DEALER) {
            $lines[] = '';
            $lines[] = '*Unit layak dikirim untuk pemeriksaan.*';
            $lines[] = $claim->approvalNotice();
            if (filled($note)) {
                $lines[] = 'Catatan admin: '.trim($note);
            }
            $lines[] = '';
            $lines[] = 'Buka tautan ini dan pilih *Setuju* untuk melanjutkan pengiriman atau *Tolak* untuk membatalkan retur.';
            $lines[] = URL::temporarySignedRoute('returns.confirmation', now()->addDays(7), ['claim' => $claim->token]);
            $lines[] = 'Tautan berlaku 7 hari. Jangan teruskan ke orang lain.';
            $lines[] = 'Kirim unit hanya setelah status berubah menjadi *Siap dikirim*.';

            return implode("\n", $lines);
        } elseif ($status === 'cancelled') {
            $lines[] = 'Anda memilih untuk membatalkan retur. Jangan kirim unit ke gudang.';
        } elseif ($status === 'approved') {
            $lines[] = $claim->depo_name
                ? "Silakan kirim unit ke depo *{$claim->depo_name}*."
                : 'Silakan kirim unit ke alamat retur yang diberikan admin.';
            $lines[] = "Cantumkan nomor retur *{$claim->number()}* pada paket.";
            $lines[] = '';
            $lines[] = $claim->approvalNotice();
        } elseif ($status === 'service') {
            $center = $claim->service_center;
            $lines[] = '*Jangan kirim unit ke depo.*';
            $lines[] = '';
            $lines[] = 'Anda bisa menghubungi Service Center melalui WhatsApp atau langsung membawa unit ke alamat berikut.';
            $lines[] = '';
            $lines[] = "*{$center['name']}*";
            $lines[] = $center['address'];
            $lines[] = "WhatsApp: +{$center['whatsapp']}";
            $lines[] = "https://wa.me/{$center['whatsapp']}";
        } elseif ($status === 'rejected') {
            $lines[] = '*Jangan kirim unit ke depo.*';
        } elseif ($status === 'completed' && $claim->freshSettlementMessage() !== null) {
            $lines[] = '';
            $lines[] = '*Hasil pemeriksaan Retur Fresh*';
            $lines[] = 'Penyelesaian: *'.$claim->inspectionResults()[$claim->resolution].'*';
            $lines[] = $claim->freshSettlementMessage();
            $lines[] = '';
            $lines[] = ($claim->resolution === 'unchanged' ? 'Alasan pengembalian: ' : 'Keterangan admin: ').($claim->inspectionReason() ?? $note);
            if (isset($claim->evidence['inspection'])) {
                $lines[] = 'Foto hasil pemeriksaan bisa Anda lihat di halaman status retur.';
            }
        } elseif ($status === 'completed') {
            $lines[] = '';
            $lines[] = '*Hasil pemeriksaan fisik*';
            if ($claim->resolution === 'unchanged') {
                $lines[] = 'Setelah kami periksa, unit belum memenuhi syarat retur. Unit akan dikembalikan kepada Anda tanpa penggantian.';
                if ($claim->inspectionReason()) {
                    $lines[] = 'Alasan: '.$claim->inspectionReason();
                }
                if (isset($claim->evidence['inspection'])) {
                    $lines[] = 'Foto hasil pemeriksaan bisa Anda lihat di halaman status retur.';
                }
            } elseif ($claim->resolution === 'replacement') {
                $lines[] = 'Unit memenuhi syarat retur dan akan diganti dengan unit baru.';
            } elseif ($claim->resolution) {
                $lines[] = 'Hasil retur: *'.DealerReturn::RESOLUTIONS[$claim->resolution].'*';
            }
            $lines[] = DealerReturn::PROGRESS[$status];
        } elseif (isset(DealerReturn::PROGRESS[$status])) {
            if ($claim->resolution) {
                $lines[] = 'Hasil retur: *'.DealerReturn::RESOLUTIONS[$claim->resolution].'*';
            }
            $lines[] = DealerReturn::PROGRESS[$status];
            if ($status === 'shipped') {
                $lines[] = "Resi ke depo: {$claim->inbound_carrier} · {$claim->inbound_tracking_number}";
            } elseif ($status === 'returning') {
                $lines[] = "Resi ke dealer: {$claim->outbound_carrier} · {$claim->outbound_tracking_number}";
            }
        }

        if ($status === 'completed') {
            if ($inspection = $claim->inspectionDetails()) {
                $lines[] = '';
                $lines[] = 'IMEI unit dan faktur '.($inspection['imei_match'] === 'yes' ? 'sesuai.' : 'tidak sesuai.');
                $lines[] = 'Hasil pengecekan: '.$inspection['findings'];
            }
            if ($claim->resolution === 'replacement' && filled($note)) {
                $lines[] = 'Catatan admin: '.$note;
            }
        }

        if (filled($note) && $status !== 'completed') {
            $lines[] = '';
            $lines[] = ($status === 'rejected' ? 'Alasan penolakan' : 'Catatan admin').': '.trim((string) $note);
        }

        $lines[] = '';
        $lines[] = 'Lihat detail lengkapnya di:';
        $lines[] = route('returns.status', $claim->token);
        $lines[] = '';
        $lines[] = 'Cek semua riwayat retur Anda di:';
        $lines[] = route('returns.track');

        return implode("\n", $lines);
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
