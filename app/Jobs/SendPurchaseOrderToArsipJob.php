<?php

namespace App\Jobs;

use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderArsipLink;
use App\Services\ScmArsipClient;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Kirim foto penerimaan barang ke satu PO di SCM Arsip. Setiap perubahan PO tujuan atau foto
 * membuat job baru, jadi job yang isinya sudah berubah saat menunggu antrean tidak mengirim apa-apa.
 */
class SendPurchaseOrderToArsipJob implements ShouldQueue
{
    use Queueable;

    /**
     * Error SCM Arsip yang bisa pulih (5xx, 429, tidak terhubung) dicoba ulang sebanyak ini, lalu gagal.
     */
    public int $maxExceptions = 5;

    public int $timeout = 120;

    /**
     * Tautan yang sudah dihapus tidak dikirim.
     */
    public bool $deleteWhenMissingModels = true;

    /**
     * PO tujuan dan path foto saat job dibuat.
     *
     * @var list<?string>
     */
    public array $queuedPayload;

    public function __construct(public PurchaseOrderArsipLink $link)
    {
        $this->queuedPayload = $link->payload();
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        // Satu tautan dikirim satu per satu; kiriman berikutnya menunggu giliran di antrean
        return [(new WithoutOverlapping((string) $this->link->id))->releaseAfter(30)->expireAfter(180)];
    }

    /**
     * Menunggu giliran tidak dihitung gagal sampai batas waktu ini.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    /**
     * Jeda antar percobaan: 1 menit, 5 menit, 15 menit, lalu 1 jam.
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [60, 300, 900, 3600];
    }

    public function handle(ScmArsipClient $client): void
    {
        $link = $this->currentLink();

        if (! $link) {
            return;
        }

        if (! $client->isConfigured()) {
            $this->finish(['status' => PurchaseOrderArsipLink::STATUS_FAILED, 'error_message' => 'SCM Arsip belum dikonfigurasi (SCM_ARSIP_URL dan SCM_ARSIP_TOKEN).']);

            return;
        }

        $photos = $link->purchaseOrder->photoPaths();

        if ($photos === []) {
            $this->finish(['status' => PurchaseOrderArsipLink::STATUS_FAILED, 'error_message' => 'Penerimaan ini belum punya foto untuk dikirim.']);

            return;
        }

        foreach ($photos as $field => $path) {
            if (! Storage::disk()->exists($path)) {
                $this->finish(['status' => PurchaseOrderArsipLink::STATUS_FAILED, 'error_message' => PurchaseOrder::PHOTO_FIELDS[$field].' tidak ditemukan di WMS. Unggah ulang fotonya.']);

                return;
            }
        }

        try {
            $client->sendPurchaseOrderPhotos($link);
        } catch (RequestException $e) {
            // 4xx (PO tidak ada, foto ditolak, token salah) tidak akan berhasil walau diulang
            if ($e->response->clientError() && $e->response->status() !== 429) {
                $this->finish([
                    'status' => PurchaseOrderArsipLink::STATUS_FAILED,
                    'error_message' => $e->response->json('message') ?: "SCM Arsip menolak foto (HTTP {$e->response->status()}).",
                ]);

                return;
            }

            $link->update(['error_message' => "SCM Arsip error (HTTP {$e->response->status()}), akan dicoba ulang otomatis."]);

            throw $e;
        } catch (ConnectionException $e) {
            $link->update(['error_message' => 'SCM Arsip tidak bisa dihubungi, akan dicoba ulang otomatis.']);

            throw $e;
        }

        $this->finish(['status' => PurchaseOrderArsipLink::STATUS_SENT, 'error_message' => null, 'sent_at' => now()]);
    }

    /**
     * Semua percobaan habis (atau job mati karena timeout). Pesan ini tampil di panel, jadi tanpa teks
     * teknis dan alamat server; detailnya ada di failed_jobs.
     */
    public function failed(?Throwable $exception): void
    {
        $reason = match (true) {
            $exception instanceof ConnectionException => 'tidak bisa dihubungi',
            $exception instanceof RequestException => "error HTTP {$exception->response->status()}",
            default => 'antrean terhenti',
        };

        $this->finish([
            'status' => PurchaseOrderArsipLink::STATUS_FAILED,
            'error_message' => "Gagal dikirim ke SCM Arsip: {$reason}. Tekan Kirim Ulang untuk mencoba lagi.",
        ]);
    }

    /**
     * Tautan terbaru dari database, atau null jika sudah dihapus atau isinya berubah sejak job ini dibuat.
     */
    private function currentLink(): ?PurchaseOrderArsipLink
    {
        $link = $this->link->fresh('purchaseOrder');

        return $link?->payload() === $this->queuedPayload ? $link : null;
    }

    /**
     * Hasil kiriman hanya dicatat jika tautannya masih sama; jika berubah, job yang lebih baru yang mencatat.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function finish(array $attributes): void
    {
        $this->currentLink()?->update($attributes);
    }
}
