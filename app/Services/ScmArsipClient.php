<?php

namespace App\Services;

use App\Models\PurchaseOrderArsipLink;
use App\Models\WarehouseDocument;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Klien HTTP ke endpoint integrasi WMS di SCM Arsip. Path `/api/integrations/whms` dan
 * field `whms_document_id` adalah kontrak milik SCM Arsip, jadi namanya tetap.
 */
class ScmArsipClient
{
    private string $baseUrl;

    private string $token;

    public function __construct(?string $baseUrl = null, ?string $token = null)
    {
        $this->baseUrl = (string) ($baseUrl ?? config('services.scm_arsip.url'));
        $this->token = (string) ($token ?? config('services.scm_arsip.token'));
    }

    public function isConfigured(): bool
    {
        return $this->baseUrl !== '' && $this->token !== '';
    }

    /**
     * Program (PO/SJ) di SCM Arsip untuk satu kode gudang, atau semua gudang jika kode tidak diisi.
     * Yang belum punya Memo/DO ada di urutan atas.
     *
     * @return array<int, array{id: string, title: string, po_sj_number: ?string, kode_gudang: string, has_memo: bool}>
     */
    public function programs(?string $kodeGudang = null): array
    {
        return $this->request()
            ->get('/api/integrations/whms/programs', filled($kodeGudang) ? ['kode_gudang' => $kodeGudang] : [])
            ->throw()
            ->json('programs', []);
    }

    /**
     * Kirim file Memo/DO ke program di SCM Arsip.
     *
     * @return array{document_id?: string, program_id?: string}
     */
    public function sendDocument(WarehouseDocument $document): array
    {
        $stream = Storage::disk('local')->readStream($document->file_path);

        if ($stream === null) {
            throw new RuntimeException("File {$document->file_path} tidak ditemukan di WMS.");
        }

        return $this->request()
            ->attach('file', $stream, $document->original_name)
            ->post('/api/integrations/whms/documents', [
                'program_id' => $document->arsip_program_id,
                'kode_gudang' => $document->kode_gudang,
                'whms_document_id' => $document->uuid,
                'uploaded_by' => (string) $document->user?->name,
            ])
            ->throw()
            ->json();
    }

    /**
     * PO di SCM Arsip untuk dipilih pada penerimaan barang, terbaru dulu, tanpa nominal dan data pajak.
     * Semua gudang ikut, karena satu petugas bisa menerima barang untuk beberapa gudang. Teks yang memuat
     * nomor PO dicari dengan digitnya saja: hasil scan "PO2609000008" dan ketikan "2612000260 (2)" tetap ketemu.
     *
     * @return list<array{program_id: string, no_po: string, nama_supplier: ?string, badan_usaha: ?string, kode_gudang: ?string, judul: ?string}>
     */
    public function searchPurchaseOrders(?string $search, int $limit): array
    {
        $rows = $this->request()
            ->timeout(8)
            ->get('/api/integrations/whms/purchase-orders', array_filter([
                'q' => self::poDigits($search) ?? trim((string) $search),
                'limit' => $limit,
            ], filled(...)))
            ->throw()
            ->json('purchase_orders');

        return collect(is_array($rows) ? $rows : [])
            ->filter(fn (mixed $row): bool => is_array($row) && filled($row['id'] ?? null))
            ->map(fn (array $row): array => [
                'program_id' => (string) $row['id'],
                'no_po' => trim((string) ($row['po_sj_number'] ?? '')),
                'nama_supplier' => $row['supplier'] ?? null,
                'badan_usaha' => $row['company_name'] ?? null,
                'kode_gudang' => $row['kode_gudang'] ?? null,
                'judul' => $row['title'] ?? null,
            ])
            ->values()
            ->all();
    }

    /**
     * Deretan 6 digit atau lebih pertama di teks, yaitu nomor PO tanpa awalan atau tambahan.
     */
    public static function poDigits(?string $text): ?string
    {
        return preg_match('/\d{6,}/', (string) $text, $digits) ? $digits[0] : null;
    }

    /**
     * Kirim foto penerimaan ke PO di SCM Arsip. Selalu menimpa, dengan uuid tautan sebagai kunci dokumen,
     * jadi kiriman ulang tidak membuat dokumen ganda dan PO yang diganti ikut memindahkan dokumennya.
     *
     * @return array<string, mixed>
     */
    public function sendPurchaseOrderPhotos(PurchaseOrderArsipLink $link): array
    {
        $order = $link->purchaseOrder;
        $request = $this->request();

        foreach ($order->photoPaths() as $field => $path) {
            $stream = Storage::disk()->readStream($path);

            if ($stream === null) {
                throw new RuntimeException("File {$path} tidak ditemukan di WMS.");
            }

            $request->attach($field, $stream, basename($path));
        }

        return $request
            ->post('/api/integrations/whms/purchase-orders/documents', [
                'program_id' => $link->arsip_program_id,
                'purchase_order_id' => $link->uuid,
                // Masuk ke nama fotonya di SCM Arsip: satu PO bisa datang dalam beberapa DO
                'no_do' => (string) $order->no_do,
                'uploaded_by' => Str::limit((string) ($order->penerima_gudang ?: $order->user?->name), 100, ''),
                'replace' => '1',
            ])
            ->throw()
            ->json() ?? [];
    }

    private function request(): PendingRequest
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('SCM Arsip belum dikonfigurasi (SCM_ARSIP_URL dan SCM_ARSIP_TOKEN).');
        }

        return Http::baseUrl(rtrim($this->baseUrl, '/'))
            ->withToken($this->token)
            ->acceptJson()
            ->timeout(60);
    }
}
